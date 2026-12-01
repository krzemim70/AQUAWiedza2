import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { aquariumCreator, registerCreatorComponent } from '../../resources/js/creator.js';
import { insideFloor } from '../../resources/js/creator/scene-layout.js';

const key = 'aikwarium.creator.v1';
const items = [{ area: 'decorations', id: 'DK0001', qty: 2 }];
const oldDraft = { schema: 1, items, planName: 'Dwie skały', tank: { mode: 'band' } };
const switches = { extended: true, stage3d: true, sceneAutoAnchors: 100 };
const storage = new Map();
let stageComponent;

beforeEach(() => {
    storage.clear();
    globalThis.window = {
        localStorage: {
            getItem: key => storage.get(key) ?? null,
            setItem: (key, value) => storage.set(key, value),
            removeItem: key => storage.delete(key),
        },
        location: new URL('https://test.example/kreator-akwarium'),
        history: { replaceState: (state, title, url) => { window.location = new URL(url, window.location); } },
        setTimeout,
        clearTimeout,
        Alpine: { data: (name, component) => { if (name === 'creatorStage') stageComponent = component; } },
    };
    registerCreatorComponent();
});

async function open(config = {}) {
    const creator = aquariumCreator({ ...switches, hasCatalog: true, bundleUrl: '/pakiet.json', ...config });
    creator.loadBundle = async () => creator.syncScene();
    await creator.init();
    return creator;
}

function stageFor(creator) {
    return Object.setPrototypeOf(stageComponent(), creator);
}

function savedPlan(payload, revision, id = 7) {
    return { id, revision, name: payload.name, editable: true, items: payload.items,
        tank: { mode: payload.liters == null ? 'band' : 'liters', liters: payload.liters },
        scene_layout: payload.scene_layout };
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
        return { ok: true, data: { planId: 7, planRevision: 'pierwsza', creatorUrl: '/kreator-akwarium?plan=7' } };
    };
    await creator.savePlan();
    assert.deepEqual(payload.scene_layout, refreshed.sceneLayout);
    assert.deepEqual(payload.items, items);
    assert.equal(storage.has(key), false);

    const reopened = await open({ initialPlan: savedPlan(payload, 'pierwsza') });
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
    let payload;
    inactive.postJson = async (url, body) => {
        payload = body;
        assert.equal(Object.hasOwn(body, 'scene_layout'), false);
        assert.equal(body.items[0].qty, 1);
        return { ok: true, data: { planId: 8, planRevision: 'zapisana', creatorUrl: '/kreator-akwarium?plan=8' } };
    };
    await inactive.savePlan();
    assert.equal(storage.has(key), false);
    const id = Number(window.location.searchParams.get('plan'));
    assert.equal(id, 8);
    const initialPlan = savedPlan(payload, 'zapisana', id);
    const refreshed = await open({ stage3d: false, initialPlan });
    assert.deepEqual(refreshed.sceneLayout, active.sceneLayout);
    assert.equal(refreshed.draftConflict, false);
    const enabled = await open({ initialPlan });
    assert.deepEqual(enabled.sceneLayout.objects, active.sceneLayout.objects.slice(0, 1));
});

test('starszy szkic nie zastępuje planu po przesunięciu skały w innej sesji', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const initial = await open();
    const first = savedPlan({ name: oldDraft.planName, items, scene_layout: initial.sceneLayout }, 'pierwsza');
    const firstSession = await open({ initialPlan: first });
    firstSession.sceneLayout.objects[1].x = 0.6;
    firstSession.persistNow();

    const current = structuredClone(first);
    current.revision = 'druga';
    current.scene_layout.objects[0].x = 0.25;
    for (const draft of [JSON.parse(storage.get(key + '.plan.7')), { ...oldDraft, scene_layout: first.scene_layout }]) {
        storage.set(key + '.plan.7', JSON.stringify(draft));
        const reopened = await open({ initialPlan: current, savePlanUrl: '/plany' });
        assert.equal(reopened.draftConflict, true);
        assert.deepEqual(reopened.sceneLayout, current.scene_layout);
        reopened.planName = 'Nowa nazwa';
        let sent;
        reopened.postJson = async (url, payload) => {
            sent = payload;
            return { ok: true, data: { planId: 7, planRevision: 'trzecia', creatorUrl: '/kreator-akwarium?plan=7' } };
        };
        await reopened.savePlan();
        assert.equal(sent.replace_plan_revision, 'druga');
        assert.deepEqual(sent.scene_layout, current.scene_layout);
    }
});

for (const persistDuringRequest of [false, true]) {
    test('odświeżenie zachowuje edycję wykonaną podczas zapisu (' + (persistDuringRequest ? 'zapisaną lokalnie' : 'oczekującą') + ')', async () => {
        storage.set(key, JSON.stringify(oldDraft));
        const initial = await open();
        const first = savedPlan({ name: oldDraft.planName, items, scene_layout: initial.sceneLayout }, 'pierwsza');
        const creator = await open({ initialPlan: first, savePlanUrl: '/plany' });
        let complete;
        let sent;
        creator.postJson = (url, payload) => {
            sent = structuredClone(payload);
            return new Promise(resolve => { complete = resolve; });
        };
        creator.sceneLayout.objects[0].x = 0.3;
        const saving = creator.savePlan();
        creator.sceneLayout.objects[1].x = 0.7;
        if (persistDuringRequest) creator.persistNow();
        else creator.scheduleSave();
        complete({ ok: true, data: { planId: 7, planRevision: 'druga', creatorUrl: '/kreator-akwarium?plan=7' } });
        await saving;

        assert.notEqual(sent.scene_layout.objects[1].x, 0.7);
        const reopened = await open({ initialPlan: savedPlan(sent, 'druga') });
        assert.equal(reopened.draftConflict, false);
        assert.deepEqual(reopened.sceneLayout, creator.sceneLayout);
        assert.equal(reopened.sceneLayout.objects[1].x, 0.7);
    });
}

test('lista sceny uwzględnia pozostałe ilości obu dekoracji przy jednej kotwicy', async () => {
    const second = { area: 'decorations', id: 'DK0002', qty: 3 };
    storage.set(key, JSON.stringify({ ...oldDraft, items: [...items, second] }));
    const creator = await open({ sceneAutoAnchors: 1 });
    assert.equal(creator.sceneLayout.objects.length, 1);
    const stage = stageFor(creator);
    assert.deepEqual(stage.cards, [items[0], { ...second, qty: 2 }]);
});

test('po odrzuceniu punktu poza dnem zapis odpowiada wartości widocznej w edytorze', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open({ savePlanUrl: '/plany' });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cylinder', diameter: 50, height: 40 });
    creator.volumeResult = { valid: true, savedLiters: 79, sizeBand: 'small' };
    creator.syncScene();
    const stage = stageFor(creator);
    stage.selectedId = stage.scene.objects[0].instanceId;
    Object.assign(stage.selectedAnchor, { x: 0.5, z: 0.25 });
    const input = { valueAsNumber: 0, value: '0' };
    stage.setAnchor('x', input);
    assert.equal(Number(input.value), 0.5);
    assert.match(stage.anchorStatus, /Przywrócono poprzednią wartość/);

    let sent;
    creator.postJson = async (url, payload) => {
        sent = payload;
        return { ok: true, data: { planId: 7, planRevision: 'zapisana', creatorUrl: '/kreator-akwarium?plan=7' } };
    };
    await creator.savePlan();
    assert.equal(sent.scene_layout.objects[0].x, Number(input.value));
    assert.equal(creator.savedPlan.planId, 7);
});
