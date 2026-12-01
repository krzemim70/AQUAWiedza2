import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { aquariumCreator } from '../../resources/js/creator.js';
import { insideFloor } from '../../resources/js/creator/scene-layout.js';

const key = 'aikwarium.creator.v1';
const items = [{ area: 'decorations', id: 'DK0001', qty: 2 }];
const oldDraft = { schema: 1, items, planName: 'Dwie skały', tank: { mode: 'band' } };
const switches = { extended: true, stage3d: true, sceneAutoAnchors: 100 };
const storage = new Map();

beforeEach(() => {
    storage.clear();
    globalThis.window = {
        localStorage: {
            getItem: key => storage.get(key),
            setItem: (key, value) => storage.set(key, value),
            removeItem: key => storage.delete(key),
        },
        location: { search: '' },
        history: { replaceState() {} },
        clearTimeout,
    };
});

async function open(config = {}) {
    const creator = aquariumCreator({ ...switches, hasCatalog: true, bundleUrl: '/pakiet.json', ...config });
    creator.loadBundle = async () => creator.syncScene();
    await creator.init();
    return creator;
}

test('stary szkic zachowuje ilości, a dwie dekoracje otrzymują odrębne kotwice', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open();
    assert.deepEqual(creator.items, items);
    const [first, second] = creator.sceneLayout.objects;
    assert.notEqual(first.instanceId, second.instanceId);
    assert.notEqual(first.x, second.x);
    assert.equal(first.catalogId, 'DK0001');
    assert.equal(second.catalogId, 'DK0001');
});

test('odświeżenie i nowa sesja zachowują współrzędne, prezentację i geometrię', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open({ savePlanUrl: '/plany' });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cuboid', length: 80, width: 35, height: 40 });
    creator.syncScene();
    creator.volumeResult = { valid: true, savedLiters: 112, sizeBand: 'medium' };
    Object.assign(creator.sceneLayout, { camera: 'top', light: 'night', period: 'year' });
    Object.assign(creator.sceneLayout.objects[0], { x: 0.2, z: 0.4, rotationDeg: 90 });
    Object.assign(creator.sceneLayout.objects[1], { x: 0.8, z: 0.7, rotationDeg: 45 });
    creator.persistNow();

    const refreshed = await open();
    assert.deepEqual(refreshed.sceneLayout, creator.sceneLayout);

    let payload;
    creator.postJson = async (url, body) => {
        payload = JSON.parse(JSON.stringify(body));
        return { ok: true, data: { planId: 7, creatorUrl: '/kreator-akwarium?plan=7' } };
    };
    await creator.savePlan();
    assert.deepEqual(payload.scene_layout, refreshed.sceneLayout);
    assert.deepEqual(payload.items, items);

    storage.clear();
    const reopened = await open({ initialPlan: {
        id: 7, name: payload.name, editable: true, items: payload.items,
        tank: { mode: 'liters', liters: payload.liters },
        scene_layout: payload.scene_layout,
    } });
    assert.deepEqual(reopened.sceneLayout, refreshed.sceneLayout);
    assert.equal(reopened.tank.length, 80);
    assert.equal(reopened.openedPlanId, 7);
});

test('walec zachowuje kotwice w kole i usuwa nadmiar po zmniejszeniu ilości', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open();
    Object.assign(creator.sceneLayout.objects[0], { x: 0, z: 0 });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cylinder', diameter: 50, height: 40 });
    creator.items[0].qty = 1;
    creator.syncScene();

    assert.equal(creator.sceneLayout.objects.length, 1);
    const { x, z } = creator.sceneLayout.objects[0];
    assert.equal(insideFloor(0, 0, 'cylinder'), false);
    assert.equal(insideFloor(x, z, 'cylinder'), true);
});

test('lokalny układ nowszej wersji jest zachowany i blokuje zapis', async () => {
    const newer = { version: 2, data: { points: [1, 2] } };
    storage.set(key, JSON.stringify({ ...oldDraft, scene_layout: newer }));
    const creator = await open({ savePlanUrl: '/plany' });
    creator.postJson = async () => assert.fail('Nowsza wersja blokuje wysłanie zapisu.');
    assert.equal(creator.layoutUnsupported, true);
    await creator.savePlan();
    creator.persistNow();
    assert.deepEqual(JSON.parse(storage.get(key)).scene_layout, newer);
});

test('wyłączenie rozszerzenia zachowuje układ w szkicu i pomija go w żądaniu zapisu', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const active = await open();
    active.persistNow();
    const inactive = await open({ stage3d: false, savePlanUrl: '/plany' });
    inactive.items[0].qty = 1;
    inactive.syncScene();
    inactive.persistNow();
    inactive.postJson = async (url, payload) => {
        assert.equal(Object.hasOwn(payload, 'scene_layout'), false);
        assert.equal(payload.items[0].qty, 1);
        return { ok: true, data: { planId: 8 } };
    };
    await inactive.savePlan();
    assert.deepEqual(JSON.parse(storage.get(key)).scene_layout, active.sceneLayout);
});
