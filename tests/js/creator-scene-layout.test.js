import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import { Box3, BufferAttribute, BufferGeometry, Group, Mesh, MeshStandardMaterial, Vector3 } from 'three';
import { aquariumCreator, registerCreatorComponent } from '../../resources/js/creator.js';
import { insideFloor } from '../../resources/js/creator/scene-layout.js';
import { mount } from '../../resources/js/creator/stage3d/index.js';
import { anchoredCardPosition, dimensions, plantHeightScale, swimmingZone } from '../../resources/js/creator/stage3d/layout.js';
import { tank } from '../../resources/js/creator/stage3d/room.js';

const key = 'aikwarium.creator.v1';
const items = [{ area: 'decorations', id: 'DK0001', qty: 2 }];
const oldDraft = { schema: 1, items, planName: 'Dwie skały', tank: { mode: 'band' } };
const switches = { extended: true, stage3d: true, sceneAutoAnchors: 100 };
const storage = new Map();
let stageComponent;

beforeEach(() => {
    storage.clear();
    globalThis.document = {};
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
        matchMedia: () => ({ matches: false }),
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

function stageFor(creator, loadStage) {
    return Object.setPrototypeOf(stageComponent(loadStage), creator);
}

async function observeStageUpdate(creator) {
    let update;
    const stage = stageFor(creator, async () => ({
        mount: () => ({ update: (...args) => { update = args; } }),
    }));
    stage.$refs = {};
    await stage.init();
    assert.equal(stage.ready, true);
    stage.refresh();
    return { stage, update };
}

test('otwarcie biblioteki przenosi fokus do panelu, a zamknięcie przywraca przycisk i zakładkę', async () => {
    const stage = stageFor(await open());
    let focused;
    const button = name => ({ focus() { focused = name; } });
    stage.$refs = { closeLibrary: button('zamknij') };
    stage.$nextTick = queueMicrotask;

    for (const [tab, name, openLibrary] of [
        ['add', 'Dodaj', opener => stage.openSceneTab('add', opener)],
        ['add', 'Tło', opener => stage.openLibrary('backdrop', opener)],
        ['scene', 'Dodaj pierwszy element', opener => stage.openLibrary('decorations', opener)],
    ]) {
        stage.sceneTab = tab;
        const opener = button(name);
        opener.focus();
        openLibrary(opener);
        await Promise.resolve();
        assert.equal(stage.sceneTab, 'add');
        assert.equal(stage.libraryOpen, true);
        assert.equal(focused, 'zamknij');

        stage.closeLibrary();
        await Promise.resolve();
        assert.equal(stage.sceneTab, tab);
        assert.equal(stage.libraryOpen, false);
        assert.equal(focused, name);
    }
});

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

test('stary szkic udostępnia kompletną scenę przy opóźnionym katalogu', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = aquariumCreator({ ...switches, hasCatalog: true, bundleUrl: '/pakiet.json' });
    let respond;
    creator.loadBundle = async () => {
        await new Promise(resolve => { respond = resolve; });
        creator.syncScene();
    };
    const loading = creator.init();
    const stage = stageFor(creator);
    assert.equal(stage.selectedAnchor, null);
    assert.deepEqual(stage.scene, {
        version: 1, tankGeometry: { mode: 'band', shape: 'cuboid' },
        camera: 'front', light: 'auto', period: 'today', objects: [],
    });
    assert.deepEqual(stage.backdrop, { kind: 'clear', sides: false });
    assert.equal(stage.cards[0].qty, 2);
    respond();
    await loading;
    assert.equal(stage.scene.objects.length, 2);
});

test('podpis zatwierdzonej fotokarty jest dostępny niezależnie od formatu miniatury', async () => {
    const creator = await open();
    const asset = {
        url: '/storage/creator/fish.ktx2?v=1', licence: 'cc_by_4', attributionRequired: true,
        author: 'Autor', source: 'Źródło',
    };
    creator.bundle = { assets: { FN0001: { alpha: asset } } };
    const stage = stageFor(creator);
    assert.equal(stage.sceneAsset('FN0001'), asset);
    assert.equal(stage.scenePhoto('FN0001'), null);
    asset.url = '/storage/creator/fish.webp?v=2';
    assert.equal(stage.scenePhoto('FN0001'), asset);
    assert.equal(stage.sceneAsset('FN0002'), undefined);
});

test('prosty widok 3D otrzymuje fotokartę KTX2 z podpisem bez miniatury', async () => {
    const creator = await open({ extended: false });
    creator.items = [{ area: 'fauna', id: 'FN0001', qty: 2 }];
    creator.recordsByKey['fauna:FN0001'] = { kind: 'Ryba' };
    const asset = {
        url: '/storage/creator/fish.ktx2?v=1', licence: 'cc_by_4', attributionRequired: true,
        author: 'Autor', source: 'Źródło',
    };
    creator.bundle = { assets: { FN0001: { alpha: asset } } };
    const { stage, update } = await observeStageUpdate(creator);
    assert.equal(stage.scene, null);
    assert.equal(update[5][0].kind, 'Ryba');
    assert.equal(update[5][0].catalogId, 'FN0001');
    assert.equal(stage.sceneAsset(stage.cards[0].id), update[6].FN0001.alpha);
    assert.equal(stage.sceneAsset(stage.cards[0].id), asset);
    assert.equal(stage.cardPhoto(stage.cards[0], []), null);
});

test('obrót ryby nie zmienia kotwicy ani historii, a obrót korzenia nadal działa', async () => {
    const creator = await open();
    creator.items = [...items, { area: 'fauna', id: 'FN0001', qty: 1 }];
    creator.syncScene();
    const stage = stageFor(creator);
    stage.selectedId = stage.scene.objects.find(object => object.area === 'fauna').instanceId;
    stage.setAnchor('rotationDeg', { valueAsNumber: 45 });
    assert.equal(stage.selectedAnchor.rotationDeg, 0);
    assert.equal(stage.historyPast.length, 0);
    stage.selectedId = stage.scene.objects.find(object => object.area === 'decorations').instanceId;
    stage.setAnchor('rotationDeg', { valueAsNumber: 45 });
    assert.equal(stage.selectedAnchor.rotationDeg, 45);
    assert.equal(stage.historyPast.length, 1);
});

test('Zapisz ustawia fokus pola nazwy po przejściu widoku, a Zakupy na nagłówku', async () => {
    const creator = await open();
    const stage = stageFor(creator);
    stage.scheduleSave = stage.loadCities = stage.maybeAutoFetchOffers = () => {};
    stage.$nextTick = async callback => callback?.();
    const focused = [];
    stage.$refs = { stepHeading6: { focus: () => focused.push('heading') } };
    document.getElementById = id => id === 'creator-step6-plan-name' ? {
        focus: () => { if (stage.step === 6) focused.push('name'); },
    } : null;
    window.matchMedia = () => ({ matches: true });
    let apply, finish;
    document.startViewTransition = update => {
        apply = update;
        return { finished: new Promise(resolve => { finish = resolve; }) };
    };
    stage.openSceneTab('save');
    assert.equal(stage.step, 1);
    await apply();
    assert.deepEqual(focused, []);
    finish();
    await Promise.resolve();
    assert.deepEqual(focused, ['name']);
    stage.openSceneTab('save');
    stage.openSceneTab('shopping');
    assert.deepEqual(focused, ['name', 'name', 'heading']);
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
        return { ok: true, data: { planId: 7, planRevision: 'pierwsza', sceneLayoutSaved: true, creatorUrl: '/kreator-akwarium?plan=7' } };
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
    const newer = { version: 99, data: { points: [1, 2] } };
    storage.set(key, JSON.stringify({ ...oldDraft, scene_layout: newer }));
    const creator = await open({ savePlanUrl: '/plany' });
    creator.postJson = async () => assert.fail('Nowsza wersja blokuje wysłanie zapisu.');
    assert.equal(creator.layoutUnsupported, true);
    await creator.savePlan();
    creator.persistNow();
    assert.deepEqual(JSON.parse(storage.get(key)).scene_layout, newer);
});

test('zmiana kroku przy innej rewizji nie nadpisuje nowszego układu', async () => {
    const seed = await open();
    const plan = savedPlan({ name: oldDraft.planName, items, scene_layout: seed.sceneLayout }, 'aktualna');
    const newer = { version: 99, data: { points: [1, 2] } };
    const planKey = key + '.plan.7';
    const snapshot = JSON.stringify({ ...oldDraft, planRevision: 'inna', scene_layout: newer });
    storage.set(planKey, snapshot);

    const creator = await open({ initialPlan: plan });
    assert.equal(creator.draftConflict, true);
    assert.equal(creator.layoutUnsupported, true);
    creator.$nextTick = () => {};
    let persist;
    window.setTimeout = callback => { persist = callback; };
    creator.goToStep(2);
    assert.equal(creator.step, 2);
    persist();
    assert.equal(storage.get(planKey), snapshot);

    const refreshed = await open({ initialPlan: plan });
    assert.equal(refreshed.layoutUnsupported, true);
    const matching = await open({ initialPlan: { ...plan, revision: 'inna' } });
    assert.deepEqual(matching.sceneLayout, newer);
});

test('zapis w starszej karcie pozostawia szkic drugiej karty do odtworzenia', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const seed = await open();
    const plan = savedPlan({ name: oldDraft.planName, items, scene_layout: seed.sceneLayout }, 'pierwsza');
    const first = await open({ initialPlan: plan, savePlanUrl: '/plany' });
    const second = await open({ initialPlan: plan });
    second.sceneLayout.objects[0].x = 0.3;
    second.persistNow();

    first.sceneLayout.objects[0].x = 0.7;
    let sent = false;
    first.postJson = async () => { sent = true; };
    await first.savePlan();
    first.persistNow();
    assert.equal(sent, false);
    assert.equal(first.draftStorageConflict, true);

    const refreshed = await open({ initialPlan: plan });
    assert.deepEqual(refreshed.sceneLayout, second.sceneLayout);
    assert.equal(refreshed.sceneLayout.objects[0].x, 0.3);
});

test('brak potwierdzenia po wyłączeniu aranżacji zachowuje przesunięcie pod nową rewizją', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const seed = await open();
    const plan = savedPlan({ name: oldDraft.planName, items, scene_layout: seed.sceneLayout }, 'pierwsza');
    const creator = await open({ initialPlan: plan, savePlanUrl: '/plany' });
    creator.sceneLayout.objects[0].x = 0.3;
    creator.postJson = async (url, payload) => {
        assert.equal(payload.scene_layout.objects[0].x, 0.3);
        return { ok: true, data: { planId: 7, planRevision: 'druga', sceneLayoutSaved: false, creatorUrl: '/kreator-akwarium?plan=7' } };
    };
    await creator.savePlan();
    assert.equal(creator.savedPlan.planId, 7);

    const refreshed = await open({ stage3d: false, initialPlan: { ...plan, revision: 'druga', scene_layout: null } });
    assert.equal(refreshed.draftConflict, false);
    assert.deepEqual(refreshed.sceneLayout, creator.sceneLayout);
    assert.equal(refreshed.sceneLayout.objects[0].x, 0.3);
});

test('logowanie, rejestracja i zgody wymagają zapisu szkicu z bieżącej karty', async () => {
    const config = { shopping: true, shoppingLoginUrl: '/zaloguj', shoppingRegisterUrl: '/rejestracja' };
    const saveDestinations = ['/kreator-akwarium/zaloguj', '/kreator-akwarium/zaloguj?cel=rejestracja', '/kreator-akwarium/zaloguj'];
    storage.set(key, JSON.stringify(oldDraft));
    const first = await open(config);
    const second = await open(config);
    const destinations = [];
    first.$nextTick = callback => callback();
    let focusCount = 0;
    first.$refs = { authDraftError: { focus: () => { focusCount++; } } };
    window.location.assign = url => destinations.push(url);

    second.items[0].qty = 6;
    assert.equal(second.persistNow(), true);
    const newerDraft = storage.get(key);
    first.items[0].qty = 3;
    const authDestinations = [config.shoppingLoginUrl, config.shoppingRegisterUrl, ...saveDestinations];
    for (const url of authDestinations) {
        first.continueToAuth(url);
        assert.match(first.authDraftError, /Szkic zmienił się w innej karcie/);
        assert.equal(storage.get(key), newerDraft);
    }
    assert.equal(focusCount, authDestinations.length);
    assert.deepEqual(destinations, []);

    const setItem = window.localStorage.setItem;
    window.localStorage.setItem = () => { throw new Error('Zapis niedostępny'); };
    second.$nextTick = () => {};
    second.continueToAuth(config.shoppingRegisterUrl);
    assert.match(second.authDraftError, /Nie udało się zapisać/);
    assert.deepEqual(destinations, []);
    window.localStorage.setItem = setItem;

    window.location.assign = url => {
        assert.equal(JSON.parse(storage.get(key)).items[0].qty, second.items[0].qty);
        destinations.push(url);
    };
    for (const [index, url] of authDestinations.entries()) {
        second.items[0].qty = index + 7;
        second.continueToAuth(url);
        assert.equal(second.authDraftError, null);
    }
    assert.deepEqual(destinations, authDestinations);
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
            return { ok: true, data: { planId: 7, planRevision: 'trzecia', sceneLayoutSaved: true, creatorUrl: '/kreator-akwarium?plan=7' } };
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
        complete({ ok: true, data: { planId: 7, planRevision: 'druga', sceneLayoutSaved: true, creatorUrl: '/kreator-akwarium?plan=7' } });
        await saving;

        assert.notEqual(sent.scene_layout.objects[1].x, 0.7);
        const reopened = await open({ initialPlan: savedPlan(sent, 'druga') });
        assert.equal(reopened.draftConflict, false);
        assert.deepEqual(reopened.sceneLayout, creator.sceneLayout);
        assert.equal(reopened.sceneLayout.objects[1].x, 0.7);
    });
}

test('lista pokazuje obie dekoracje, a renderer pobiera tylko jedną kotwicę', async () => {
    const second = { area: 'decorations', id: 'DK0002', qty: 3 };
    storage.set(key, JSON.stringify({ ...oldDraft, items: [...items, second] }));
    const creator = await open({ sceneAutoAnchors: 1 });
    assert.equal(creator.sceneLayout.objects.length, 1);
    const { stage, update } = await observeStageUpdate(creator);
    assert.deepEqual(stage.cards, [items[0], { ...second, qty: 2 }]);
    assert.deepEqual(update[5].map(object => [object.instanceId, object.catalogId]), [
        [stage.scene.objects[0].instanceId, second.id],
    ]);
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


test('historia i odswiezenie zachowuja sklad i kotwice', async () => {
    const creator = await open();
    const stage = stageFor(creator);
    let focused;
    stage.$refs = {
        addFirst: { focus: () => { focused = 'dodaj'; } },
        sceneList: { querySelector: selector => selector === 'li[data-stage-card] > button' && stage.scene.objects.length
            ? { focus: () => { focused = stage.scene.objects[0].instanceId; } } : null },
    };
    stage.$nextTick = callback => callback();
    creator.setQty('decorations', 'DK0001', 1);
    creator.syncScene();
    creator.setQty('decorations', 'DK0001', 2);
    creator.syncScene();
    const [first, second] = creator.sceneLayout.objects;
    assert.notEqual(first.instanceId, second.instanceId);
    stage.selectedId = first.instanceId;
    stage.setAnchor('rotationDeg', { valueAsNumber: 90 });
    assert.equal(stage.sceneLayout.objects[0].rotationDeg, 90);
    const before = structuredClone(stage.sceneLayout.objects);
    stage.offersResult = {};
    stage.selectedId = second.instanceId;
    stage.removeAnchor();
    assert.equal(stage.offersStale, true);
    assert.equal(stage.items[0].qty, 1);
    assert.equal(focused, first.instanceId);
    focused = null;
    stage.offersStale = false;
    stage.restoreEdit(stage.historyPast, stage.historyFuture);
    assert.equal(stage.offersStale, true);
    assert.deepEqual(stage.sceneLayout.objects, before);
    assert.equal(stage.items[0].qty, 2);
    stage.offersStale = false;
    stage.restoreEdit(stage.historyFuture, stage.historyPast);
    assert.equal(stage.offersStale, true);
    assert.equal(stage.items[0].qty, 1);
    assert.deepEqual(stage.sceneLayout.objects, [before[0]]);
    const refreshed = await open();
    assert.deepEqual(refreshed.sceneLayout.objects, stage.sceneLayout.objects);
    assert.deepEqual(refreshed.items, stage.items);
    stage.selectedId = first.instanceId;
    stage.removeAnchor();
    assert.equal(focused, 'dodaj');
    stage.clearDraft();
    assert.equal(stage.historyPast.length, 0);
    assert.equal(stage.historyFuture.length, 0);
});


test('spozniona odpowiedz ofert nie potwierdza zmienionego skladu', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open({ offersUrl: '/oferty', isAuthenticated: true, canOffers: true });
    let resolve;
    creator.postJson = () => new Promise(done => { resolve = done; });
    const pending = creator.fetchOffers();
    creator.items[0].qty = 1;
    resolve({ ok: true, data: { missing: [] } });
    await pending;
    assert.notDeepEqual(creator.offersResult, { missing: [] });
    assert.equal(creator.offersLoading, false);
});

test('powrót po logowaniu pobiera oferty bazowego szkicu i zachowuje miasto bez dodawania do koszyka', async () => {
    const guest = await open({ shopping: true });
    guest.items = [{ area: 'decorations', id: 'DK0001', qty: 6 }];
    guest.syncScene();
    guest.sceneLayout.period = 'year';
    guest.changeOffersCity('Wieliczka');

    const creator = aquariumCreator({ ...switches, hasCatalog: true, bundleUrl: '/pakiet.json',
        shopping: true, initialAction: 'zakupy', isAuthenticated: true, canOffers: true, offersUrl: '/oferty', cartAddUrl: '/koszyk' });
    creator.$nextTick = () => {};
    creator.loadBundle = async () => { creator.bundle = {}; };
    const calls = [];
    creator.postJson = async (url, body) => {
        calls.push([url, body]);
        return { ok: true, data: { groups: [], missing: [] } };
    };

    await creator.init();
    assert.equal(creator.step, 6);
    assert.deepEqual(calls, [['/oferty', { city: 'Wieliczka', items: guest.items }]]);
    assert.equal(creator.items[0].qty, 6);
    creator.changeOffersCity('Kraków');
    assert.equal(creator.offersResult, null);
    assert.equal(calls[1][1].city, 'Kraków');
});

test('ponowienie po błędzie sieci pokazuje najpierw ofertę na stanie z innej placówki', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open({ offersUrl: '/oferty', isAuthenticated: true, canOffers: true, shopping: true });
    creator.postJson = async () => { throw new Error('Sieć niedostępna'); };
    await creator.fetchOffers();
    assert.match(creator.offersError, /Nie udało się połączyć/);
    assert.equal(creator.offersResult, null);

    const line = { area: 'decorations', id: 'DK0001', name: 'Skała testowa' };
    creator.postJson = async () => ({
        ok: true, data: { groups: [
            { locationId: 1, lines: [{ ...line, offerId: 10, priceGrosze: 500, inStock: false }] },
            { locationId: 2, lines: [{ ...line, offerId: 20, priceGrosze: 1200, inStock: true }] },
        ] },
    });
    await creator.fetchOffers();
    assert.equal(creator.offersError, null);
    assert.deepEqual(creator.offersByProduct[0].offers.map(offer => offer.offerId), [20, 10]);
});

test('koszyk placówki używa wybranego wariantu, jego dostępnej ilości i nie zmienia planu', async () => {
    const plan = [{ ...items[0], qty: 6 }];
    storage.set(key, JSON.stringify({ ...oldDraft, items: plan }));
    const creator = await open({ shopping: true, cartAddUrl: '/koszyk' });
    const selected = { offerId: 20, priceGrosze: 1200, wanted: 6, takeQty: 4, selected: true };
    const cheaper = { offerId: 10, priceGrosze: 600, wanted: 6, takeQty: 6, selected: false };
    const requests = [];
    creator.postJson = async (url, body) => {
        requests.push({ url, body });
        return { ok: true, data: { addedUnits: 4 } };
    };

    await creator.addLocationToCart({ lines: [cheaper, selected] });
    assert.deepEqual(requests, [{ url: '/koszyk', body: { lines: [{ offer_id: 20, wanted: 6, take_qty: 4 }] } }]);
    assert.equal(requests[0].body.lines[0].take_qty * selected.priceGrosze, 4800);
    assert.deepEqual(creator.items, plan);
});


test('sam okres, samo światło i sama kamera zapisują się w szkicu', async () => {
    let creator = await open();
    for (const [field, value] of [['period', 'year'], ['light', 'night'], ['camera', 'top']]) {
        stageFor(creator).setPresentation(field, value);
        creator = await open();
        assert.equal(creator.sceneLayout[field], value);
    }
    assert.equal(creator.sceneLayout.period, 'year');
    assert.equal(creator.sceneLayout.light, 'night');
});

test('zakotwiczona ryba zachowuje poziomą pozycję i korzysta tylko z rozpoznanej strefy', () => {
    const position = value => anchoredCardPosition({ area: 'fish', zone: swimmingZone(value), x: 0.25, z: 0.5 });
    assert.deepEqual(position('Przy dnie'), { x: -0.25, y: -0.27, z: 0 });
    assert.deepEqual(position('Powierzchnia'), { x: -0.25, y: 0.28, z: 0 });
    assert.deepEqual(position('Dno lub powierzchnia'), { x: -0.25, y: 0, z: 0 });
});

test('wynik z dowodem zmienia wyłącznie kadr i znika po powrocie do stanu wyjściowego', async t => {
    const creator = await open({ simulation: true });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cuboid', length: 80, width: 35, height: 40 });
    creator.items = [
        { area: 'flora', id: 'FL0001', qty: 1 },
        { area: 'flora', id: 'FL0002', qty: 1 },
        { area: 'fauna', id: 'FN0001', qty: 2 },
    ];
    creator.syncScene();
    creator.recordsByKey['fauna:FN0001'] = { zone: 0, kind: 'Ryba' };
    creator.recordsByKey['flora:FL0001'] = { plantSize: '5 cm' };
    creator.recordsByKey['flora:FL0002'] = { plantSize: '5 cm' };
    creator.offersResult = { totalPriceCents: 1300 };
    const asset = { url: '/roslina.webp', scaleCm: 5 };
    const fact = { batchId: 7, period: 'threeMonths', initial: {}, conditions: {}, source: 'Źródło testowe', quote: 'Cytat testowy' };
    creator.bundle = {
        batchId: 7, dicts: { zones: ['Dno'] }, assets: { FN0001: { alpha: { url: '/ryba.webp', scaleCm: 5 } } },
        simulationFacts: [
            { ...fact, id: 1, subject: 'flora:FL0001', feature: 'growth', value: { min: 8, max: 12 },
                initial: { stage: 'sadzonka', size_cm: 5 }, conditions: { light_hours: { min: 7, max: 8 }, co2: false, water_change: true, filter_type: 'gąbkowy' },
                labels: { filter_type: 'Rodzaj filtra' } },
            { ...fact, id: 2, subject: 'fauna:FN0001', feature: 'zone', value: 'dno' },
            { ...fact, id: 3, subject: 'fauna:FN0001', feature: 'population', value: { min: 3, max: 3 },
                initial: { count: 2, ph: 7, temp_c: 24 } },
        ],
    };
    let rendered;
    let camera;
    let scheduled;
    const labels = new Map();
    const plantLabels = () => [...labels.values()];
    const reduced = Object.assign(new EventTarget(), { matches: false });
    const canvas = Object.assign(new EventTarget(), {
        remove() {},
        getBoundingClientRect: () => ({ left: 0, top: 0, right: 800, bottom: 400, width: 800, height: 400 }),
    });
    document = Object.assign(new EventTarget(), {
        createElement() { return { style: {}, dataset: {}, remove() {} }; },
        createElementNS() {
            return Object.assign(new class extends EventTarget {
                set src(url) { queueMicrotask(() => this.dispatchEvent(new Event('load'))); }
            }(), { width: 1, height: 1 });
        },
    });
    const globals = {
        matchMedia: () => reduced,
        IntersectionObserver: class {
            constructor(callback) { this.callback = callback; }
            observe() { this.callback([{ isIntersecting: true }]); }
            disconnect() {}
        },
        ResizeObserver: class { observe() {} disconnect() {} },
        MutationObserver: class { observe() {} disconnect() {} },
        requestAnimationFrame: callback => { scheduled = callback; return 1; },
        cancelAnimationFrame: () => { scheduled = null; },
    };
    Object.assign(globalThis, globals);
    const renderer = {
        domElement: canvas, extensions: { has: () => false },
        setPixelRatio() {}, getPixelRatio: () => 1, dispose() {}, shadowMap: {},
        render(scene, view) { rendered = scene; camera = view; },
    };
    const updateCalls = [];
    const placements = [];
    let opening;
    let moveAnchor;
    const stage = stageFor(creator, async () => ({
        mount(viewport, list, onFailure, onAsset, onMove) {
            moveAnchor = onMove;
            const mounted = mount(viewport, list, onFailure, onAsset, onMove, renderer,
                (area, id, x, z) => placements.push(z));
            return {
                ...mounted,
                update(...args) {
                    opening = args[7].opening;
                    updateCalls.push(['FL0001', 'FL0002'].map(id => args[5].find(object => object.catalogId === id)?.heightCm));
                    mounted.update(...args);
                },
            };
        },
    }));
    stage.$refs = {
        viewport: {
            append(node) { if (node.dataset?.anchorId) labels.set(node.dataset.anchorId, node); },
            contains: node => Boolean(node),
            closest: () => ({ contains: () => true }),
            parentElement: { style: { setProperty() {} } }, clientWidth: 800, clientHeight: 400,
        },
        sceneList: { querySelectorAll: () => [] },
    };
    t.after(() => {
        stage.destroy();
        for (const key of Object.keys(globals)) delete globalThis[key];
    });
    await stage.init();
    assert.equal(stage.ready, true);
    const snapshot = () => structuredClone({
        items: stage.items, geometry: stage.scene.tankGeometry, anchors: stage.scene.objects,
        compatibility: stage.compatibility, offers: stage.offersResult, offersStale: stage.offersStale,
    });
    const before = snapshot();
    const growth = () => stage.simulationRows.find(row => row.feature === 'growth' && row.subject === 'flora:FL0001');
    const population = () => stage.simulationRows.find(row => row.feature === 'population');
    const size = dimensions(stage.tank);
    const draw = (now = 16) => {
        const callback = scheduled;
        scheduled = null;
        callback(now);
    };
    const refresh = () => {
        creator.updateSimulation();
        stage.refresh();
    };
    const meshFor = id => {
        const object = creator.scene.objects.find(entry => entry.catalogId === id);
        return rendered.children.flatMap(group => group.children).find(group => group.userData.instanceId === object.instanceId);
    };
    const frame = () => {
        draw();
        return ['FL0001', 'FL0002'].map(id => Number(new Box3().setFromObject(meshFor(id)).getSize(new Vector3()).y.toFixed(5)));
    };
    stage.libraryOpen = true;
    refresh();
    await new Promise(resolve => setImmediate(resolve));
    const baseline = frame();
    assert.equal(plantLabels().length, 2);
    assert.ok(plantLabels().every(label => !label.hidden));
    assert.deepEqual(baseline, [0.75, 0.75]);
    assert.deepEqual(updateCalls.at(-1), [5, 5]);
    assert.equal(stage.scene.period, 'today');
    assert.equal(stage.simulationStatus, 'Dziś · Dane dla 0 z 8 cech.');
    const fish = meshFor('FN0001');
    const [card] = fish.children;
    const restingPosition = fish.position.clone();
    const restingOrientation = card.quaternion.clone();
    draw(66);
    assert.ok(fish.position.equals(restingPosition));
    assert.ok(card.quaternion.equals(restingOrientation));

    stage.libraryOpen = false;
    stage.refresh();
    frame();
    assert.equal(opening, true);
    assert.ok(plantLabels().every(label => label.hidden));
    stage.openSceneTab('scene');
    stage.selectedId = creator.scene.objects.find(object => object.catalogId === 'FL0001').instanceId;
    stage.refresh();
    frame();
    assert.equal(opening, false);
    assert.ok(plantLabels().every(label => !label.hidden));

    stage.setPresentation('period', 'threeMonths');
    refresh();
    assert.equal(stage.scene.period, 'threeMonths');
    assert.match(population().explanation, /Liczebność.*pH.*Temperatura/);
    const input = (group, key, value) => {
        const field = stage.simulationFields.find(entry => entry.group === group).fields.find(field => field.key === key);
        stage.simulationInput(field, value);
    };
    input('flora:FL0001', 'stage', 'sadzonka');
    input('flora:FL0001', 'size_cm', '5');
    input('fauna:FN0001', 'count', '2');
    input('fauna:FN0001', 'ph', '7');
    input('fauna:FN0001', 'temp_c', '24');
    refresh();
    assert.match(growth().explanation, /Czas oświetlenia.*Podawanie CO₂.*Podmiana wody.*Rodzaj filtra/);
    const conditions = stage.simulationFields.find(entry => entry.group === 'conditions').fields;
    assert.deepEqual(conditions.map(field => field.label),
        ['Czas oświetlenia (godz.)', 'Podawanie CO₂', 'Podmiana wody', 'Rodzaj filtra']);
    input('conditions', 'light_hours', '7');
    input('conditions', 'co2', 'false');
    input('conditions', 'water_change', 'true');
    input('conditions', 'filter_type', 'gąbkowy');
    refresh();
    assert.equal(stage.simulationStatus, 'Za 3 miesiące · Dane dla 3 z 8 cech.');
    assert.equal(stage.simulationValue(growth().value), '8–12');
    assert.equal(stage.simulationValue(population().value), '3');
    const [evidence] = growth().evidence;
    assert.equal(evidence.source, 'Źródło testowe');
    assert.equal(evidence.quote, 'Cytat testowy');
    assert.equal(evidence.fact.batchId, 7);
    assert.equal(stage.simulationConstraints(evidence.fact.conditions, evidence.fact.labels), 'Czas oświetlenia (godz.) = 7–8, Podawanie CO₂ = nie, Podmiana wody = tak, Rodzaj filtra = gąbkowy');
    assert.equal(stage.fishBehavior('FN0001'), 'Strefa pływania — dno · Stadność — brak danych');
    assert.deepEqual(creator.selectedZones, [['dno', 2]]);
    assert.equal(stage.fishZone('FN0001'), 0);
    assert.deepEqual(updateCalls.at(-1), [8, 5]);
    assert.deepEqual(frame(), [1.2, 0.75]);
    assert.ok(plantLabels().every(label => label.hidden));
    const directions = new Set();
    let narrowing = false;
    for (let i = 1; i <= 300; i++) {
        const previousX = fish.position.x;
        draw(16 + i * 50);
        const dx = fish.position.x - previousX;
        const facing = new Vector3(1, 0, 0).applyQuaternion(card.quaternion).applyQuaternion(camera.quaternion.clone().invert()).x;
        if (Math.abs(facing) < 0.25) narrowing = true;
        if (i > 1 && Math.abs(facing) > 0.9 && Math.abs(dx) > 0.001) {
            assert.equal(Math.sign(facing), Math.sign(dx));
            directions.add(Math.sign(dx));
        }
    }
    assert.deepEqual(directions, new Set([-1, 1]));
    assert.ok(narrowing);
    creator.simulationEnds['flora:FL0001'] = 'max';
    stage.refresh();
    assert.deepEqual(updateCalls.at(-1), [12, 5]);
    assert.deepEqual(frame(), [1.8, 0.75]);
    assert.equal(plantHeightScale(size, {}, 12), null);
    assert.equal(plantHeightScale(dimensions({ mode: 'band' }), asset, 12), null);
    assert.deepEqual(snapshot(), before);

    stage.setPresentation('period', 'year');
    refresh();
    assert.equal(stage.scene.period, 'year');
    assert.equal(stage.simulationStatus, 'Brak danych dla tego okresu');
    assert.equal(growth().reason, 'noFact');
    assert.match(stage.fishBehavior('FN0001'), /Strefa pływania — brak danych/);
    assert.deepEqual(creator.selectedZones, [['brak danych', 2]]);
    assert.deepEqual(updateCalls.at(-1), [5, 5]);
    assert.deepEqual(frame(), baseline);
    assert.ok(plantLabels().every(label => label.hidden));
    assert.deepEqual(snapshot(), before);

    creator.config.simulation = false;
    refresh();
    assert.deepEqual(frame(), baseline);
    assert.ok(plantLabels().every(label => !label.hidden));
    assert.equal(stage.scene.period, 'year');
    creator.config.simulation = true;

    stage.setPresentation('period', 'today');
    refresh();
    assert.equal(stage.scene.period, 'today');
    assert.equal(stage.simulationStatus, 'Dziś · Dane dla 0 z 8 cech.');
    assert.deepEqual(updateCalls.at(-1), [5, 5]);
    assert.deepEqual(frame(), baseline);
    assert.ok(plantLabels().every(label => !label.hidden));
    assert.deepEqual(snapshot(), before);

    stage.paused = true;
    stage.refresh();
    draw();
    assert.equal(scheduled, null);
    Object.assign(creator.tank, { shape: 'cylinder', diameter: 80 });
    stage.setPresentation('camera', 'top');
    stage.refresh();
    draw();
    const cylinder = rendered.children.find(group => group.visible && group.children.some(mesh => mesh.geometry?.type === 'TorusGeometry'));
    const surface = cylinder.children.find(mesh => mesh.geometry?.type === 'CircleGeometry');
    assert.equal(surface.position.y, tank.water);
    assert.equal(surface.rotation.x, -Math.PI / 2);
    assert.equal(surface.geometry.parameters.radius, tank.width / 2);
    assert.equal(surface.material.depthWrite, false);
    Object.assign(creator.tank, { shape: 'cuboid' });
    stage.setPresentation('camera', 'front');
    stage.paused = false;
    reduced.matches = true;
    reduced.dispatchEvent(new Event('change'));
    stage.refresh();
    draw();
    assert.equal(scheduled, null);

    creator.items.push(items[0]);
    creator.syncScene();
    stage.refresh();
    draw();
    const root = stage.scene.objects.find(object => object.area === 'decorations');
    const initial = { x: root.x, z: root.z };
    const grab = { dataset: { anchorId: root.instanceId } };
    const pointer = (type, y) => document.dispatchEvent(Object.assign(new Event(type), {
        pointerId: 1, isPrimary: true, button: 0, pointerType: 'mouse',
        clientX: 400, clientY: y,
    }));
    document.closest = selector => selector.startsWith('.creator-stage-label') ? grab : null;
    pointer('pointerdown', 200);
    pointer('pointermove', 180);
    pointer('pointermove', 160);
    assert.equal(root.z, initial.z);
    pointer('pointerup', 160);
    assert.equal(root.x, initial.x);
    assert.equal(root.z, initial.z + 0.1);
    assert.equal(stage.historyPast.length, 1);
    stage.recompute = () => stage.syncScene();
    stage.restoreEdit(stage.historyPast, stage.historyFuture);
    assert.equal(stage.selectedAnchor.z, initial.z);

    const libraryCard = { dataset: { creatorPlace: 'decorations', catalogId: root.catalogId } };
    document.closest = selector => selector === '[data-creator-place]' ? libraryCard : null;
    for (const y of [220, 180]) {
        pointer('pointerdown', 320);
        pointer('pointermove', y);
        pointer('pointerup', y);
    }
    assert.equal(placements.length, 2);
    assert.ok(placements[1] > placements[0]);

    let focused;
    stage.$refs.admireReturn = { focus: () => { focused = 'return'; } };
    stage.$refs.sceneListHeading = { focus: () => { focused = 'scene'; } };
    stage.$nextTick = callback => queueMicrotask(callback);
    stage.startAdmire({ focus: () => { focused = 'admire'; } });
    await Promise.resolve();
    assert.equal(focused, 'return');
    stage.refresh();
    draw();
    assert.ok(plantLabels().every(label => label.hidden));
    canvas.dispatchEvent(new Event('webglcontextlost'));
    await Promise.resolve();
    assert.equal(stage.ready, false);
    assert.equal(stage.failed, true);
    assert.equal(stage.admire, false);
    assert.equal(stage.sceneTab, 'scene');
    assert.equal(focused, 'scene');
    assert.equal(stage.scene.objects.length, 6);

    const anchor = stage.scene.objects[0];
    stage.setPresentation('period', 'year');
    moveAnchor(anchor.instanceId, 0.3, 0.4, true);
    assert.equal(stage.scene.period, 'today');
    assert.equal(anchor.x, 0.3);
    assert.equal(anchor.z, 0.4);
});

test('edycja składu i kotwic w obu przyszłych okresach przełącza na Dziś przed zapisem', async () => {
    const creator = await open({ simulation: true });
    creator.recompute = () => creator.syncScene();
    creator.setQty('decorations', 'DK0001', 2);
    const stage = stageFor(creator);
    stage.$nextTick = () => {};
    for (const period of ['threeMonths', 'year']) {
        stage.setPresentation('period', period);
        stage.selectedId = stage.scene.objects[0].instanceId;
        stage.setAnchor('x', { valueAsNumber: 0.3 });
        assert.equal(stage.scene.period, 'today');
        assert.equal(stage.selectedAnchor.x, 0.3);

        stage.setPresentation('period', period);
        stage.removeAnchor();
        assert.equal(stage.scene.period, 'today');
        assert.equal(creator.qtyOf('decorations', 'DK0001'), 1);

        stage.setPresentation('period', period);
        creator.setQty('decorations', 'DK0001', 0);
        assert.equal(stage.scene.period, 'today');
        assert.equal(creator.qtyOf('decorations', 'DK0001'), 0);
        assert.equal(stage.scene.objects.length, 0);
        creator.setQty('decorations', 'DK0001', 2);
    }
    creator.persistNow();
});

test('wyczyszczenie szkicu i ponowne dodanie rośliny wymaga nowych danych prognozy', async () => {
    const creator = await open({ simulation: true });
    creator.$nextTick = () => {};
    creator.$refs = {};
    creator.recompute = () => creator.syncScene();
    const fact = { batchId: 7, period: 'threeMonths', source: 'Źródło testowe', quote: 'Cytat testowy' };
    creator.bundle = { batchId: 7, simulationFacts: [
        { ...fact, id: 1, subject: 'flora:FL0001', feature: 'zone', value: 'tło',
            initial: { stage: 'sadzonka' }, conditions: { light_hours: 7 } },
        { ...fact, id: 2, subject: 'tank', feature: 'maturation', value: 'etap pomiarowy',
            initial: { stage: 'start' }, conditions: { ammonia_mg_l: 0, nitrite_mg_l: 0 } },
    ] };
    creator.setQty('flora', 'FL0001', 1);
    creator.scene.period = 'threeMonths';
    creator.simulationInitial = { tank: { stage: 'start' }, 'flora:FL0001': { stage: 'sadzonka' } };
    creator.simulationConditions = { light_hours: 7 };
    creator.simulationObservations = { ammonia_mg_l: 0, nitrite_mg_l: 0 };
    creator.simulationEnds = { 'flora:FL0001': 'max' };
    creator.updateSimulation();
    assert.equal(creator.simulationResults['flora:FL0001'].zone, 'tło');
    assert.equal(creator.simulationResults.tank.maturation, 'etap pomiarowy');

    creator.clearDraft();
    assert.equal(creator.scene.period, 'today');
    assert.deepEqual(creator.items, []);
    assert.deepEqual(creator.simulationInitial, { tank: {} });
    assert.deepEqual(creator.simulationConditions, {});
    assert.deepEqual(creator.simulationObservations, {});
    assert.deepEqual(creator.simulationEnds, {});
    creator.setQty('flora', 'FL0001', 1);
    creator.scene.period = 'threeMonths';
    creator.updateSimulation();
    assert.equal(creator.simulationResults['flora:FL0001'].zone, null);
    assert.equal(creator.simulationResults.tank.maturation, null);
    assert.equal(creator.simulationRows.find(row => row.feature === 'maturation').reason, 'initial');
    creator.simulationInitial.tank.stage = 'inne stadium';
    creator.updateSimulation();
    const maturation = creator.simulationRows.find(row => row.feature === 'maturation');
    assert.equal(maturation.reason, 'conditions');
    assert.equal(maturation.value, null);
    assert.match(maturation.explanation, /Amoniak.*Azotyny.*Stan początkowy nie pasuje.*Stadium/i);
});

test('wspólny klucz ma etykietę podmiotu w formularzu i etykietę faktu w dowodzie', async () => {
    const creator = await open({ simulation: true });
    creator.items = ['FL0001', 'FL0002'].map(id => ({ area: 'flora', id, qty: 1 }));
    creator.syncScene();
    creator.scene.period = 'threeMonths';
    const fact = { batchId: 7, period: 'threeMonths', feature: 'zone', value: 'tło', initial: { size: 5 },
        conditions: {}, source: 'Źródło testowe', quote: 'Cytat testowy' };
    creator.bundle = { batchId: 7, simulationFacts: [
        { ...fact, id: 1, subject: 'flora:FL0001', labels: { size: 'Wysokość' } },
        { ...fact, id: 2, subject: 'flora:FL0002', labels: { size: 'Szerokość' } },
    ] };
    creator.updateSimulation();
    assert.deepEqual(creator.simulationFields.map(({ group, fields }) => [group, fields[0].label]), [
        ['flora:FL0001', 'Wysokość'], ['flora:FL0002', 'Szerokość'],
    ]);
    assert.deepEqual(creator.simulationRows.filter(row => row.feature === 'zone').map(row => row.explanation), [
        'Stan początkowy — brak pasujących danych (Wysokość)',
        'Stan początkowy — brak pasujących danych (Szerokość)',
    ]);
    creator.simulationInitial = { 'flora:FL0001': { size: 5 }, 'flora:FL0002': { size: 5 } };
    creator.updateSimulation();
    const evidence = creator.simulationRows.filter(row => row.feature === 'zone').map(row => row.evidence[0].fact);
    assert.deepEqual(evidence.map(fact => creator.simulationConstraints(fact.initial, fact.labels)), [
        'Wysokość = 5', 'Szerokość = 5',
    ]);
});

test('warunek o dwóch znaczeniach nie korzysta ze wspólnej wartości', async () => {
    const creator = await open({ simulation: true });
    creator.items = ['FL0001', 'FL0002'].map(id => ({ area: 'flora', id, qty: 1 }));
    creator.syncScene();
    creator.scene.period = 'threeMonths';
    const fact = { batchId: 7, period: 'threeMonths', feature: 'zone', value: 'tło', initial: {},
        conditions: { size: 5 }, source: 'Źródło testowe', quote: 'Cytat testowy' };
    creator.bundle = { batchId: 7, simulationFacts: [
        { ...fact, id: 1, subject: 'flora:FL0001', labels: { size: 'Wysokość' } },
    ] };
    const [height] = creator.simulationFields[0].fields;
    creator.simulationInput(height, '5');
    creator.updateSimulation();
    assert.equal(creator.simulationResults['flora:FL0001'].zone, 'tło');

    creator.bundle.simulationFacts.push(
        { ...fact, id: 2, subject: 'flora:FL0002', labels: { size: 'Szerokość' } },
    );
    creator.updateSimulation();
    assert.deepEqual(creator.simulationFields, []);
    assert.deepEqual(creator.simulationRows.filter(row => row.feature === 'zone').map(row => [row.value, row.explanation]), [
        [null, 'Warunki lub pomiary — brak pasujących danych (Wysokość)'],
        [null, 'Warunki lub pomiary — brak pasujących danych (Szerokość)'],
    ]);

    creator.bundle.simulationFacts[1].period = 'year';
    creator.updateSimulation();
    assert.equal(creator.simulationResults['flora:FL0001'].zone, null);
    creator.scene.period = 'year';
    creator.updateSimulation();
    assert.equal(creator.simulationResults['flora:FL0002'].zone, null);
});

test('folia z bocznymi szybami zapisuje się i cofa bez zmiany widoku, światła i okresu', async () => {
    const creator = await open({ simulation: true });
    const stage = stageFor(creator);
    assert.deepEqual(stage.backdrop, { kind: 'black', sides: false });
    assert.equal(stage.recordPlantHeight({ plantSize: 'Średnia (10-30 cm)' }), 10);
    assert.equal(stage.recordPlantHeight({ plantSize: 'Wysoka (>30 cm)' }), 30);
    assert.equal(stage.recordPlantHeight({ plantSize: 'B. mała (< 5 cm)' }), 5);
    assert.equal(stage.recordPlantHeight({ plantSize: 'Wysoka' }), null);
    stage.selectBackdrop('navy', true);
    stage.setPresentation('camera', 'top');
    stage.setPresentation('light', 'night');
    stage.setPresentation('period', 'year');
    const reopened = await open({ simulation: true });
    assert.deepEqual(reopened.backdrop, { kind: 'navy', sides: true });
    stage.restoreEdit(stage.historyPast, stage.historyFuture);
    assert.deepEqual(stage.backdrop, { kind: 'black', sides: false });
    assert.deepEqual([stage.scene.camera, stage.scene.light, stage.scene.period], ['top', 'night', 'year']);
    stage.restoreEdit(stage.historyFuture, stage.historyPast);
    assert.deepEqual(stage.backdrop, { kind: 'navy', sides: true });

    storage.set(key, JSON.stringify(oldDraft));
    const legacy = await open();
    assert.deepEqual(legacy.backdrop, { kind: 'clear', sides: false });
    assert.equal(legacy.foilShoppingLabel, null);
});

test('zakupy folii do walca uwzględniają odsłonięty łuk z przodu', async () => {
    const creator = await open();
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cylinder', diameter: 50, height: 40 });
    creator.syncScene();
    const stage = stageFor(creator);
    assert.equal(stage.foilShoppingLabel, 'Folia tła akwarium — czarna, 78.5 × 40 cm');
    stage.selectBackdrop('black', true);
    assert.equal(stage.foilShoppingLabel, 'Folia tła akwarium — czarna, 141.1 × 40 cm');
});

test('lista zakupów liczy samą folię jako jedną pozycję i jedną sztukę', async () => {
    const creator = await open();
    const stage = stageFor(creator);
    assert.deepEqual(creator.items, []);
    assert.equal(creator.shoppingQuantityLabel, '1 poz. (1 szt.)');
    stage.selectBackdrop('clear', false);
    assert.equal(creator.shoppingQuantityLabel, '0 poz. (0 szt.)');
});

test('opis pustej sceny zmienia się z piasku na żwir', async () => {
    const stage = stageFor(await open());
    assert.equal(stage.emptySceneLabel, 'Pusty zbiornik z piaskiem');
    stage.setFinish('ground', 'gravel');
    assert.equal(stage.emptySceneLabel, 'Pusty zbiornik ze żwirem');
    assert.equal(stage.scene.objects.length, 0);
    assert.equal(stage.cards.length, 0);
});

test('otwarcie zapisu Za rok bez symulacji przekazuje do sceny okres edycji', async () => {
    const creator = await open({ simulation: true });
    creator.items = [{ area: 'flora', id: 'FL0001', qty: 1 }];
    creator.syncScene();
    stageFor(creator).setPresentation('period', 'year');

    const reopened = await open({ simulation: false });
    const { stage, update } = await observeStageUpdate(reopened);
    assert.equal(stage.scene.period, 'year');
    assert.equal(update[5][0].catalogId, 'FL0001');
    assert.equal(update[7].period, 'today');
    assert.equal(JSON.parse(storage.get(key)).scene_layout.period, 'year');
});

test('błąd starszego żądania ofert nie nadpisuje nowszego żądania', async () => {
    storage.set(key, JSON.stringify(oldDraft));
    const creator = await open({ offersUrl: '/oferty', isAuthenticated: true, canOffers: true });
    let rejectOlder;
    let resolveNewer;
    creator.postJson = () => new Promise((resolve, reject) => { rejectOlder = reject; });
    const older = creator.fetchOffers();
    creator.postJson = () => new Promise(resolve => { resolveNewer = resolve; });
    const newer = creator.fetchOffers();
    rejectOlder(new Error('Brak połączenia'));
    await older;
    assert.equal(creator.offersLoading, true);
    assert.equal(creator.offersError, null);

    resolveNewer({ ok: true, data: { groups: [], missing: [] } });
    await newer;
    assert.equal(creator.offersLoading, false);
    assert.deepEqual(creator.offersResult, { groups: [], missing: [] });
});

function sharedBundleFixture() {
    const band = { code: 'medium', index: 0, label: 'Średnie', volume: 175, maxLiters: 250 };
    return {
        version: '7-test',
        batchId: 7,
        assets: {},
        dicts: {
            tankTypes: ['Ogólne / Towarzyskie', 'Roślinne'],
            tankBands: [band],
            fishBands: ['Małe'],
            tempBands: [],
            phBands: [],
            temperaments: [],
            zones: ['Dno', 'Środek', 'Góra'],
            co2Needs: [],
        },
        rules: {
            weights: [4, 3, 2, 1],
            maxFishGap: 3,
            fitThresholds: [50, 70, 85],
            searchMinChars: 3,
            compatSeverity: {},
            compatChecks: [],
            tankBands: [band],
            limits: { volume_l: { min: 1, max: 1000 }, dimension_cm: { min: 1, max: 200 } },
            equipmentCategories: ['Filtracja'],
            equipmentMissingSpecsNote: 'Brak danych.',
            careGroups: {
                startTaskCategory: 'Start',
                fishFoodDomain: 'Ryby',
                shrimpFoodDomain: 'Krewetki',
                plantDomains: [],
                testingTaskKind: 'Test',
                snailFoodMissingText: 'Brak danych.',
            },
        },
        fauna: [{ id: 'FN0001', name: 'Neon', kind: 'Ryba', size: 0, temp: null, ph: [], tankSizes: [0], tankTypes: [0], temperament: null, zone: 1 }],
        flora: [],
        equipment: [],
        care: [],
        decorations: [{ id: 'DK0001', name: 'Skała testowa', kind: 'Skały' }],
    };
}

async function openWithRealBundle(bundleData, url, config = {}) {
    window.location = new URL(url, 'https://test.example');
    const creator = aquariumCreator({
        ...switches,
        hasCatalog: true,
        bundleUrl: '/pakiet.json',
        shareLimits: { length: 7000, items: 500, quantity: 9999 },
        ...config,
    });
    creator.$nextTick = callback => callback?.();
    creator.$refs = { shareButton: { focus() {} } };
    globalThis.fetch = async () => new Response(JSON.stringify(bundleData), {
        status: 200,
        headers: { 'content-type': 'application/json' },
    });
    await creator.init();
    return creator;
}

test('import z linku wiąże zgodę z konkretnym szkicem: odmowa, druga karta i zapis planu', async t => {
    const originalFetch = globalThis.fetch;
    t.after(() => { globalThis.fetch = originalFetch; });
    const bundleData = sharedBundleFixture();

    const sender = await openWithRealBundle(bundleData, '/kreator-akwarium');
    sender.items = [{ area: 'decorations', id: 'DK0001', qty: 1 }];
    sender.syncScene();
    Object.assign(sender.sceneLayout, {
        backdrop: { kind: 'navy', sides: true },
        ground: 'gravel',
        objects: [{ instanceId: 'jan@example.com — prywatny', area: 'decorations', catalogId: 'DK0001', x: 0.35, z: 0.6, rotationDeg: 90 }],
    });
    await sender.shareSet();
    assert.ok(sender.sharedUrl.includes('?zestaw='));
    const rawToken = new URL(sender.sharedUrl).searchParams.get('zestaw');
    assert.doesNotMatch(Buffer.from(rawToken, 'base64url').toString('utf8'), /jan@example\.com|prywatny/);

    // 1. Odbiorca bez szkicu wczytuje zestaw automatycznie.
    storage.clear();
    const fresh = await openWithRealBundle(bundleData, sender.sharedUrl);
    assert.equal(fresh.incomingSet, null);
    assert.equal(window.location.searchParams.has('zestaw'), false);
    assert.deepEqual(fresh.items, [{ area: 'decorations', id: 'DK0001', qty: 1 }]);
    assert.deepEqual(fresh.sceneLayout.backdrop, { kind: 'navy', sides: true });
    assert.deepEqual(fresh.sceneLayout.objects, [{ instanceId: 'anchor-1', area: 'decorations', catalogId: 'DK0001', x: 0.35, z: 0.6, rotationDeg: 90 }]);

    // 2. Odmowa zachowuje istniejący szkic odbiorcy i przenosi fokus na przycisk udostępnienia.
    const ownDraft = JSON.stringify({
        schema: 1, batchId: 7, step: 2, planName: 'Mój szkic', offersCity: null,
        tank: { mode: 'band', sizeBand: 'medium', type: 'Ogólne / Towarzyskie', shape: 'cuboid' },
        items: [{ area: 'fauna', id: 'FN0001', qty: 3 }],
        scene_layout: null,
    });
    storage.set(key, ownDraft);
    const refusing = await openWithRealBundle(bundleData, sender.sharedUrl);
    let focusedShare = false;
    refusing.$refs = { shareButton: { focus() { focusedShare = true; } } };
    assert.notEqual(refusing.incomingSet, null);
    refusing.dismissSharedSet();
    assert.equal(refusing.incomingSet, null);
    assert.equal(window.location.searchParams.has('zestaw'), false);
    assert.equal(focusedShare, true);
    assert.equal(storage.get(key), ownDraft);
    assert.deepEqual(refusing.items, [{ area: 'fauna', id: 'FN0001', qty: 3 }]);

    // 3. Zmiana w drugiej karcie blokuje zastąpienie i nie nadpisuje nowszego szkicu.
    storage.set(key, ownDraft);
    const firstTab = await openWithRealBundle(bundleData, sender.sharedUrl);
    assert.notEqual(firstTab.incomingSet, null);
    const secondTabDraft = JSON.stringify({ ...JSON.parse(ownDraft), planName: 'Zmiana z drugiej karty' });
    storage.set(key, secondTabDraft);
    firstTab.acceptSharedSet();
    assert.equal(firstTab.draftStorageConflict, true);
    assert.equal(firstTab.incomingSet, null);
    assert.equal(storage.get(key), secondTabDraft);

    // 4. Zapis planu na koncie zamyka pytanie i uniemożliwia późniejsze nadpisanie szkicu gościa.
    storage.set(key, ownDraft);
    const savingUser = await openWithRealBundle(bundleData, sender.sharedUrl, { savePlanUrl: '/plany' });
    assert.notEqual(savingUser.incomingSet, null);
    let finishSave;
    savingUser.postJson = () => new Promise(resolve => { finishSave = resolve; });
    const savePromise = savingUser.savePlan();
    assert.equal(savingUser.planSaving, true);
    savingUser.acceptSharedSet();
    assert.notEqual(savingUser.incomingSet, null);
    finishSave({ ok: true, data: { planId: 12, planRevision: 'rev-1', sceneLayoutSaved: true, creatorUrl: '/kreator-akwarium?plan=12' } });
    await savePromise;
    assert.equal(savingUser.incomingSet, null);
    assert.equal(savingUser.openedPlanId, 12);
    assert.equal(window.location.searchParams.get('plan'), '12');
    assert.equal(storage.has(key), false);
    savingUser.acceptSharedSet();
    assert.equal(storage.has(key), false);

    // 5. Akceptacja przy niezmienionym szkicu gościa podmienia szkic na zestaw z linku.
    storage.set(key, ownDraft);
    const accepting = await openWithRealBundle(bundleData, sender.sharedUrl);
    accepting.acceptSharedSet();
    assert.equal(accepting.incomingSet, null);
    assert.equal(accepting.draftStorageConflict, false);
    assert.equal(accepting.shareStatus, 'Wczytano udostępniony zestaw.');
    assert.deepEqual(accepting.items, [{ area: 'decorations', id: 'DK0001', qty: 1 }]);
    assert.deepEqual(JSON.parse(storage.get(key)).scene_layout.backdrop, { kind: 'navy', sides: true });
});

test('udostępnienie i odczyt zachowują tło, pozycję i obrót również po wyłączeniu flag sceny', async t => {
    const originalFetch = globalThis.fetch;
    t.after(() => { globalThis.fetch = originalFetch; });
    const bundleData = sharedBundleFixture();

    const active = await openWithRealBundle(bundleData, '/kreator-akwarium');
    active.items = [{ area: 'decorations', id: 'DK0001', qty: 1 }];
    active.syncScene();
    Object.assign(active.sceneLayout, {
        backdrop: { kind: 'navy', sides: true },
        ground: 'gravel',
        objects: [{ instanceId: 'sekret@example.com', area: 'decorations', catalogId: 'DK0001', x: 0.25, z: 0.7, rotationDeg: 135 }],
    });
    active.persistNow();

    const disabled = await openWithRealBundle(bundleData, '/kreator-akwarium', { extended: false, stage3d: false });
    assert.equal(disabled.scene, null);
    await disabled.shareSet();
    assert.ok(disabled.sharedUrl.includes('?zestaw='));
    const rawToken = new URL(disabled.sharedUrl).searchParams.get('zestaw');
    assert.doesNotMatch(Buffer.from(rawToken, 'base64url').toString('utf8'), /sekret@example\.com/);

    storage.clear();
    const receivedOff = await openWithRealBundle(bundleData, disabled.sharedUrl, { extended: false, stage3d: false });
    assert.equal(receivedOff.shareStatus, 'Wczytano udostępniony zestaw.');
    assert.deepEqual(receivedOff.sceneLayout.backdrop, { kind: 'navy', sides: true });
    assert.deepEqual(receivedOff.sceneLayout.objects, [{ instanceId: 'anchor-1', area: 'decorations', catalogId: 'DK0001', x: 0.25, z: 0.7, rotationDeg: 135 }]);

    const reopenedOn = await openWithRealBundle(bundleData, '/kreator-akwarium', { extended: true, stage3d: true });
    assert.deepEqual(reopenedOn.backdrop, { kind: 'navy', sides: true });
    assert.equal(reopenedOn.scene.ground, 'gravel');
    assert.deepEqual(reopenedOn.scene.objects, [{ instanceId: 'anchor-1', area: 'decorations', catalogId: 'DK0001', x: 0.25, z: 0.7, rotationDeg: 135 }]);
});

test('eksport PNG używa czytelnych licencji, ponawia po przejściowym błędzie zasobu, zgłasza przepełnienie i ładuje lekkie tekstury 768 WebP', async t => {
    const originalFetch = globalThis.fetch;
    const originalRequest = globalThis.Request;
    const loadedImages = [];
    const fetchedUrls = [];
    const drawnLines = [];
    const downloads = [];
    let fishAttempts = 0;

    const hdrHeader = new TextEncoder().encode('#?RADIANCE\nFORMAT=32-bit_rle_rgbe\n\n-Y 1 +X 1\n');
    const hdrBytes = new Uint8Array(hdrHeader.length + 4);
    hdrBytes.set(hdrHeader);
    hdrBytes.set([128, 128, 128, 128], hdrHeader.length);
    const manifest = [
        { id: 'studio_small_09', authors: ['Sergej Majboroda'], source: 'https://polyhaven.com/a/studio_small_09', licence: 'CC0' },
        { id: 'Ground092A', authors: ['ambientCG (Lennart Demes)'], source: 'https://ambientcg.com/view?id=Ground092A', licence: 'CC0' },
    ];

    globalThis.Request = class {
        constructor(url, init = {}) {
            this.url = String(url);
            Object.assign(this, init);
        }
    };
    globalThis.fetch = async input => {
        const url = typeof input === 'string' ? input : input.url;
        fetchedUrls.push(url);
        if (url.endsWith('manifest.json')) {
            return new Response(JSON.stringify(manifest), { status: 200, headers: { 'content-type': 'application/json' } });
        }
        if (url.endsWith('.hdr')) {
            return new Response(hdrBytes, { status: 200 });
        }
        return new Response('', { status: 404 });
    };

    const reduced = Object.assign(new EventTarget(), { matches: false });
    const canvas = Object.assign(new EventTarget(), {
        remove() {},
        getBoundingClientRect: () => ({ left: 0, top: 0, right: 800, bottom: 400, width: 800, height: 400 }),
    });
    globalThis.document = Object.assign(new EventTarget(), {
        createElement(tag) {
            if (tag === 'canvas') {
                return {
                    width: 0,
                    height: 0,
                    getContext: () => ({
                        font: '',
                        fillStyle: '',
                        measureText: text => ({ width: text.length * 10 }),
                        drawImage() {},
                        fillRect() {},
                        fillText(line) { drawnLines.push(line); },
                    }),
                    toBlob: callback => callback(new Blob(['png'], { type: 'image/png' })),
                };
            }
            if (tag === 'a') {
                return {
                    href: '',
                    download: '',
                    click() { downloads.push({ href: this.href, download: this.download }); },
                };
            }
            return { style: {}, dataset: {}, remove() {} };
        },
        createElementNS() {
            return Object.assign(new class extends EventTarget {
                set src(url) {
                    loadedImages.push(url);
                    const fail = url === '/storage/creator/fish.webp' && fishAttempts++ === 0;
                    queueMicrotask(() => this.dispatchEvent(new Event(fail ? 'error' : 'load')));
                }
            }(), { width: 100, height: 50 });
        },
    });
    const globals = {
        matchMedia: () => reduced,
        IntersectionObserver: class {
            constructor(callback) { this.callback = callback; }
            observe() { this.callback([{ isIntersecting: true }]); }
            disconnect() {}
        },
        ResizeObserver: class { observe() {} disconnect() {} },
        requestAnimationFrame: () => 1,
        cancelAnimationFrame: () => {},
    };
    Object.assign(globalThis, globals);
    window.setTimeout = callback => { callback(); return 0; };

    const renderer = {
        domElement: canvas,
        extensions: { has: () => false },
        setPixelRatio() {},
        getPixelRatio: () => 1,
        setSize() {},
        getSize: target => target.set(800, 400),
        getContext: () => ({ isContextLost: () => false }),
        dispose() {},
        shadowMap: {},
        info: { render: { triangles: 23000 } },
        render() {},
    };

    const creator = await open();
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cuboid', length: 80, width: 35, height: 40 });
    creator.bundle = { assets: {} };
    const stage = stageFor(creator, async () => ({
        mount: (viewport, list, onFailure, onAsset, onMove, _, onPlace) =>
            mount(viewport, list, onFailure, onAsset, onMove, renderer, onPlace),
    }));
    stage.$nextTick = async callback => callback?.();
    stage.$refs = {
        viewport: { append() {}, contains: () => false, closest: () => null, clientWidth: 800, clientHeight: 400, dataset: {} },
        sceneList: { querySelectorAll: () => [] },
    };
    t.after(() => {
        stage.destroy();
        globalThis.fetch = originalFetch;
        globalThis.Request = originalRequest;
        for (const name of Object.keys(globals)) delete globalThis[name];
    });

    await stage.init();
    stage.refresh();
    await new Promise(resolve => setImmediate(resolve));

    // Pusty zbiornik pobiera wyłącznie 3 lekkie tekstury 768 WebP bez plików 2K ani dekoracji GLTF.
    assert.deepEqual(loadedImages.slice(0, 3).sort(), [
        '/creator-materials/ground092a/Ground092A_768-AO-Roughness.webp',
        '/creator-materials/ground092a/Ground092A_768-Color.webp',
        '/creator-materials/ground092a/Ground092A_768-NormalGL.webp',
    ]);
    assert.equal(loadedImages.some(url => /2K|\.jpg$/i.test(url)), false);
    assert.equal(fetchedUrls.some(url => /\.gltf$|\.glb$/i.test(url)), false);

    // Przejściowy błąd fotokarty -> komunikat i udane ponowienie z czytelnymi licencjami i „wycięto tło”.
    creator.items = [
        { area: 'fauna', id: 'FN0001', qty: 1 },
        { area: 'decorations', id: 'DK0009', qty: 1 },
    ];
    creator.recordsByKey = {
        'fauna:FN0001': { name: 'Neon', kind: 'Ryba' },
        'decorations:DK0009': { name: 'Piasek kwarcowy', kind: 'Podłoża' },
    };
    creator.bundle = {
        assets: {
            FN0001: { alpha: { url: '/storage/creator/fish.webp', scaleCm: 4, author: 'Jan Kowalski', source: 'Archiwum', licence: 'cc_by_4', attributionRequired: true } },
            DK0009: { sand: { url: '/storage/creator/sand.webp', author: 'Producent', source: 'Katalog', licence: 'manufacturer_consent', attributionRequired: true } },
        },
    };
    creator.syncScene();
    stage.refresh();

    await stage.downloadPng();
    assert.equal(stage.pngStatus, 'Nie udało się pobrać kadru PNG. Sprawdź dostępność zasobów i podglądu 3D, a potem ponów próbę.');
    assert.equal(downloads.length, 0);

    await stage.downloadPng();
    assert.equal(stage.pngStatus, 'Kadr PNG jest gotowy.');
    assert.equal(downloads.length, 1);
    assert.equal(downloads[0].download, 'akwarium.png');
    const creditsText = drawnLines.join('\n');
    assert.match(creditsText, /Jan Kowalski · Archiwum · CC BY 4\.0 · wycięto tło/);
    assert.match(creditsText, /Producent · Katalog · Zgoda producenta/);
    assert.doesNotMatch(creditsText, /cc_by_4|manufacturer_consent/);

    // Przepełnienie podpisów zwraca komunikat o liczbie podpisów, a nie o błędzie WebGL.
    const manyItems = [];
    const manyRecords = {};
    const manyAssets = {};
    for (let i = 1; i <= 32; i++) {
        const id = 'FN' + String(i).padStart(4, '0');
        manyItems.push({ area: 'fauna', id, qty: 1 });
        manyRecords['fauna:' + id] = { name: 'Ryba ' + i, kind: 'Ryba' };
        manyAssets[id] = { alpha: { url: '/storage/creator/fish-' + i + '.webp', scaleCm: 4, author: 'Autor ' + i, source: 'Źródło ' + i, licence: 'cc_by_4', attributionRequired: true } };
    }
    creator.items = manyItems;
    creator.recordsByKey = manyRecords;
    creator.bundle = { assets: manyAssets };
    creator.syncScene();
    stage.refresh();

    await stage.downloadPng();
    assert.equal(stage.pngStatus, 'Podpisy zasobów nie mieszczą się w kadrze. Zmniejsz liczbę różnych zasobów.');
});

function minimalFishGlb(triangles = 200) {
    const positions = new Float32Array(triangles * 9);
    for (let i = 0; i < triangles; i++) {
        const x0 = -0.5 + (i / triangles);
        const x1 = -0.5 + ((i + 1) / triangles);
        const o = i * 9;
        positions[o] = x0;
        positions[o + 1] = -0.15;
        positions[o + 2] = 0;
        positions[o + 3] = x1;
        positions[o + 4] = -0.15;
        positions[o + 5] = 0;
        positions[o + 6] = (x0 + x1) / 2;
        positions[o + 7] = 0.15;
        positions[o + 8] = 0;
    }
    const geometry = new BufferGeometry();
    geometry.setAttribute('position', new BufferAttribute(positions, 3));
    const material = new MeshStandardMaterial({ transparent: true });
    const mesh = new Mesh(geometry, material);
    const scene = new Group();
    scene.add(mesh);
    return { scene, mesh, geometry, material };
}

function countVisibleTriangles(root) {
    let total = 0;
    root.traverse(node => {
        if (!node.isMesh || !node.geometry) return;
        for (let current = node; current; current = current.parent) {
            if (!current.visible) return;
        }
        const geometry = node.geometry;
        if (geometry.index) total += Math.floor(geometry.index.count / 3);
        else if (geometry.attributes?.position) total += Math.floor(geometry.attributes.position.count / 3);
    });
    return total;
}

async function flushMicrotasks(rounds = 6) {
    for (let i = 0; i < rounds; i++) {
        await new Promise(resolve => setImmediate(resolve));
    }
}

function createFishStageHarness(t, glbModels, { onRender } = {}) {
    const originalFetch = globalThis.fetch;
    const originalRequest = globalThis.Request;
    const labels = [];
    const drawnLines = [];
    const gltfCalls = new Map();
    let renderedScene = null;
    let scheduled = null;

    const hdrHeader = new TextEncoder().encode('#?RADIANCE\nFORMAT=32-bit_rle_rgbe\n\n-Y 1 +X 1\n');
    const hdrBytes = new Uint8Array(hdrHeader.length + 4);
    hdrBytes.set(hdrHeader);
    hdrBytes.set([128, 128, 128, 128], hdrHeader.length);
    const manifest = [
        { id: 'studio_small_09', authors: ['Sergej Majboroda'], source: 'https://polyhaven.com/a/studio_small_09', licence: 'CC0' },
        { id: 'Ground092A', authors: ['ambientCG (Lennart Demes)'], source: 'https://ambientcg.com/view?id=Ground092A', licence: 'CC0' },
    ];

    globalThis.Request = class {
        constructor(url, init = {}) {
            this.url = String(url);
            Object.assign(this, init);
        }
    };
    globalThis.fetch = async input => {
        const url = typeof input === 'string' ? input : input.url;
        if (url.endsWith('manifest.json')) {
            return new Response(JSON.stringify(manifest), { status: 200, headers: { 'content-type': 'application/json' } });
        }
        if (url.endsWith('.hdr')) {
            return new Response(hdrBytes, { status: 200 });
        }
        return new Response('', { status: 404 });
    };

    const reduced = Object.assign(new EventTarget(), { matches: false });
    const canvas = Object.assign(new EventTarget(), {
        remove() {},
        getBoundingClientRect: () => ({ left: 0, top: 0, right: 800, bottom: 400, width: 800, height: 400 }),
    });
    globalThis.document = Object.assign(new EventTarget(), {
        createElement(tag) {
            if (tag === 'canvas') {
                return {
                    width: 0,
                    height: 0,
                    getContext: () => ({
                        font: '',
                        fillStyle: '',
                        measureText: text => ({ width: text.length * 10 }),
                        drawImage() {},
                        fillRect() {},
                        fillText(line) { drawnLines.push(line); },
                    }),
                    toBlob: callback => callback(new Blob(['png'], { type: 'image/png' })),
                };
            }
            if (tag === 'a') {
                return { href: '', download: '', click() {} };
            }
            const node = { style: {}, dataset: {}, textContent: '', hidden: false, remove() { node.removed = true; } };
            return node;
        },
        createElementNS() {
            return Object.assign(new class extends EventTarget {
                set src() { queueMicrotask(() => this.dispatchEvent(new Event('load'))); }
            }(), { width: 120, height: 60 });
        },
    });
    const globals = {
        matchMedia: () => reduced,
        IntersectionObserver: class {
            constructor(callback) { this.callback = callback; }
            observe() { this.callback([{ isIntersecting: true }]); }
            disconnect() {}
        },
        ResizeObserver: class { observe() {} disconnect() {} },
        requestAnimationFrame: callback => { scheduled = callback; return 1; },
        cancelAnimationFrame: () => { scheduled = null; },
    };
    Object.assign(globalThis, globals);
    window.setTimeout = callback => { callback(); return 0; };

    const renderer = {
        domElement: canvas,
        extensions: { has: () => false },
        setPixelRatio() {},
        getPixelRatio: () => 1,
        setSize() {},
        getSize: target => target.set(800, 400),
        getContext: () => ({ isContextLost: () => false }),
        dispose() {},
        shadowMap: {},
        info: { render: { triangles: 0 } },
        render(scene, camera) {
            renderedScene = scene;
            this.info.render.triangles = countVisibleTriangles(scene);
            onRender?.(scene, camera);
        },
    };
    const gltfLoader = {
        async loadAsync(url) {
            gltfCalls.set(url, (gltfCalls.get(url) ?? 0) + 1);
            const fixture = glbModels[url];
            if (!fixture) throw new Error('Brak modelu ' + url);
            return { scene: fixture.scene };
        },
    };
    const viewport = {
        append(node) { if (node !== canvas) labels.push(node); },
        contains: () => false,
        closest: () => null,
        clientWidth: 800,
        clientHeight: 400,
        dataset: {},
    };
    const draw = (now = 16) => {
        const callback = scheduled;
        scheduled = null;
        if (callback) callback(now);
    };
    t.after(() => {
        globalThis.fetch = originalFetch;
        globalThis.Request = originalRequest;
        for (const name of Object.keys(globals)) delete globalThis[name];
    });
    return {
        reduced,
        renderer,
        gltfLoader,
        viewport,
        labels,
        drawnLines,
        gltfCalls,
        draw,
        scene: () => renderedScene,
        mountStage: (vp, list, onFailure, onAsset, onMove, _, onPlace) =>
            mount(vp, list, onFailure, onAsset, onMove, renderer, onPlace, gltfLoader),
    };
}

test('ryba wybiera glb przed alpha i brakiem, skaluje z lengthCm, współdzieli zasoby i zgłasza model ze zdjęcia', async t => {
    const fishModel = minimalFishGlb(200);
    const harness = createFishStageHarness(t, {
        '/storage/creator/fn1.glb': fishModel,
        '/storage/creator/fn4.glb': minimalFishGlb(150),
    });

    const creator = await open({ fishTriangleLimit: 60000 });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cuboid', length: 80, width: 35, height: 40 });
    creator.items = [
        { area: 'fauna', id: 'FN0001', qty: 2 },
        { area: 'fauna', id: 'FN0002', qty: 1 },
        { area: 'fauna', id: 'FN0003', qty: 1 },
        { area: 'fauna', id: 'FN0004', qty: 1 },
    ];
    creator.recordsByKey = {
        'fauna:FN0001': { name: 'Bojownik', kind: 'Ryba' },
        'fauna:FN0002': { name: 'Neon', kind: 'Ryba' },
        'fauna:FN0003': { name: 'Brak zasobu', kind: 'Ryba' },
        'fauna:FN0004': { name: 'Brak skali', kind: 'Ryba' },
    };
    creator.bundle = {
        assets: {
            FN0001: {
                glb: { url: '/storage/creator/fn1.glb', scaleCm: 6, author: 'Autor modelu', source: 'Sesja', licence: 'cc_by_4', attributionRequired: true },
                alpha: { url: '/storage/creator/fn1.webp', scaleCm: 6, author: 'Autor karty', source: 'Archiwum', licence: 'cc_by_4', attributionRequired: true },
            },
            FN0002: {
                alpha: { url: '/storage/creator/fn2.webp', scaleCm: 4, author: 'Autor karty', source: 'Archiwum', licence: 'own_photo', attributionRequired: true },
            },
            FN0004: {
                glb: { url: '/storage/creator/fn4.glb', scaleCm: null, author: 'Autor modelu', source: 'Sesja', licence: 'own_photo', attributionRequired: true },
            },
        },
    };
    creator.syncScene();

    const stage = stageFor(creator, async () => ({ mount: harness.mountStage }));
    stage.$nextTick = async callback => callback?.();
    stage.$refs = { viewport: harness.viewport, sceneList: { querySelectorAll: () => [] } };
    t.after(() => stage.destroy());

    await stage.init();
    stage.refresh();
    await flushMicrotasks();
    harness.draw(16);

    const groupFor = id => harness.scene().children.flatMap(g => g.children).filter(g => {
        const anchor = creator.scene.objects.find(o => o.instanceId === g.userData.instanceId);
        return anchor?.catalogId === id;
    });
    const fn1Groups = groupFor('FN0001');
    assert.equal(fn1Groups.length, 2);
    assert.equal(harness.gltfCalls.get('/storage/creator/fn1.glb'), 1);

    const fn1Meshes = fn1Groups.map(group => {
        const meshes = [];
        group.traverse(node => { if (node.isMesh) meshes.push(node); });
        return meshes[0];
    });
    assert.equal(fn1Meshes[0].geometry, fishModel.geometry);
    assert.equal(fn1Meshes[1].geometry, fishModel.geometry);
    assert.equal(fn1Meshes[0].material, fishModel.material);
    assert.equal(fn1Meshes[1].material, fishModel.material);
    assert.equal(fn1Meshes[0].receiveShadow, true);
    assert.equal(fn1Meshes[0].castShadow, false);
    assert.equal(Number(fn1Groups[0].children[0].scale.x.toFixed(4)), 0.9);

    const [fn2Group] = groupFor('FN0002');
    assert.equal(fn2Group.children[0].geometry.type, 'PlaneGeometry');
    assert.equal(Number(fn2Group.children[0].geometry.parameters.width.toFixed(4)), 0.6);

    const fn3Id = creator.scene.objects.find(o => o.catalogId === 'FN0003').instanceId;
    const fn4Id = creator.scene.objects.find(o => o.catalogId === 'FN0004').instanceId;
    assert.equal(stage.assetStates[fn3Id], 'missing');
    assert.equal(stage.assetStates[fn4Id], 'missing');
    assert.ok(harness.labels.some(l => l.textContent.includes('Brak zasobu') && l.textContent.includes('Zdjęcie sceny — brak danych')));
    assert.ok(harness.labels.some(l => l.textContent.includes('Brak skali') && l.textContent.includes('Skala — brak danych')));

    assert.equal(stage.sceneAsset('FN0001'), creator.bundle.assets.FN0001.glb);
    assert.equal(stage.sceneAssetKind('FN0001'), 'model ze zdjęcia');
    assert.equal(stage.sceneAssetKind('FN0002'), 'wycięto tło');
    assert.ok(stage.sceneSources.some(s => s.name === 'Bojownik' && s.kind === 'model ze zdjęcia' && s.author === 'Autor modelu'));
    assert.ok(Number(harness.viewport.dataset.triangles) >= 402);
});

test('próg trójkątów przełącza kolejne egzemplarze gatunku na kartę alpha i wlicza ryby do data-triangles', async t => {
    const fishModel = minimalFishGlb(200);
    const glbOnlyModel = minimalFishGlb(200);
    const harness = createFishStageHarness(t, {
        '/storage/creator/fn1.glb': fishModel,
        '/storage/creator/fn2.glb': glbOnlyModel,
    });

    const creator = await open({ fishTriangleLimit: 300 });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cuboid', length: 80, width: 35, height: 40 });
    creator.recordsByKey = {
        'fauna:FN0001': { name: 'Neon', kind: 'Ryba' },
        'fauna:FN0002': { name: 'Bojownik bez karty', kind: 'Ryba' },
    };
    creator.bundle = {
        assets: {
            FN0001: {
                glb: { url: '/storage/creator/fn1.glb', scaleCm: 4, author: 'Autor', source: 'Sesja', licence: 'own_photo', attributionRequired: false },
                alpha: { url: '/storage/creator/fn1.webp', scaleCm: 4, author: 'Autor', source: 'Archiwum', licence: 'own_photo', attributionRequired: false },
            },
            FN0002: {
                glb: { url: '/storage/creator/fn2.glb', scaleCm: 5, author: 'Autor', source: 'Sesja', licence: 'own_photo', attributionRequired: false },
            },
        },
    };
    creator.syncScene();

    const stage = stageFor(creator, async () => ({ mount: harness.mountStage }));
    stage.$nextTick = async callback => callback?.();
    stage.$refs = { viewport: harness.viewport, sceneList: { querySelectorAll: () => [] } };
    t.after(() => stage.destroy());

    await stage.init();
    stage.refresh();
    await flushMicrotasks();
    harness.draw(16);
    const emptyTriangles = Number(harness.viewport.dataset.triangles);

    creator.items = [{ area: 'fauna', id: 'FN0001', qty: 3 }];
    creator.syncScene();
    stage.refresh();
    await flushMicrotasks();
    harness.draw(32);

    const groups = creator.scene.objects.map(anchor =>
        harness.scene().children.flatMap(g => g.children).find(g => g.userData.instanceId === anchor.instanceId));
    const meshOf = group => {
        const found = [];
        group.traverse(node => { if (node.isMesh) found.push(node); });
        return found[0];
    };
    assert.equal(meshOf(groups[0]).geometry, fishModel.geometry);
    assert.equal(meshOf(groups[1]).geometry.type, 'PlaneGeometry');
    assert.equal(meshOf(groups[2]).geometry.type, 'PlaneGeometry');
    assert.equal(Number(harness.viewport.dataset.triangles) - emptyTriangles, 204);

    // Brak karty alpha -> mimo przekroczenia progu egzemplarz nadal korzysta z modelu 3D.
    creator.items = [
        { area: 'fauna', id: 'FN0001', qty: 3 },
        { area: 'fauna', id: 'FN0002', qty: 1 },
    ];
    creator.syncScene();
    stage.refresh();
    await flushMicrotasks();
    harness.draw(48);
    const fn2Anchor = creator.scene.objects.find(o => o.catalogId === 'FN0002');
    const fn2Group = harness.scene().children.flatMap(g => g.children).find(g => g.userData.instanceId === fn2Anchor.instanceId);
    assert.equal(meshOf(fn2Group).geometry, glbOnlyModel.geometry);
});

test('fala w shaderze modelu ryby zależy od prędkości, wyłącza się przy reduced-motion i PNG oraz obraca głową w kierunku ruchu', async t => {
    const fishModel = minimalFishGlb(120);
    let clockDuringRender = null;
    const harness = createFishStageHarness(t, {
        '/storage/creator/fn1.glb': fishModel,
    }, {
        onRender() {
            clockDuringRender = fishModel.material.userData?.fishClock?.value ?? null;
        },
    });

    const creator = await open({ simulation: true, fishTriangleLimit: 60000 });
    Object.assign(creator.tank, { mode: 'dimensions', shape: 'cuboid', length: 80, width: 35, height: 40 });
    creator.items = [{ area: 'fauna', id: 'FN0001', qty: 1 }];
    creator.recordsByKey = { 'fauna:FN0001': { name: 'Bojownik', kind: 'Ryba' } };
    creator.bundle = {
        batchId: 7,
        assets: {
            FN0001: {
                glb: { url: '/storage/creator/fn1.glb', scaleCm: 6, author: 'Jan Kowalski', source: 'Sesja', licence: 'cc_by_4', attributionRequired: true },
            },
        },
        simulationFacts: [
            { id: 1, batchId: 7, subject: 'fauna:FN0001', feature: 'zone', period: 'today', value: 'środek', initial: {}, conditions: {}, source: 'Źródło', quote: 'Cytat' },
        ],
    };
    creator.syncScene();
    creator.updateSimulation();

    const stage = stageFor(creator, async () => ({ mount: harness.mountStage }));
    stage.$nextTick = async callback => callback?.();
    stage.$refs = { viewport: harness.viewport, sceneList: { querySelectorAll: () => [] } };
    t.after(() => stage.destroy());

    await stage.init();
    stage.refresh();
    await flushMicrotasks();
    harness.draw(16);

    const fakeShader = { uniforms: {}, vertexShader: 'void main() {\n#include <begin_vertex>\n}' };
    fishModel.material.onBeforeCompile(fakeShader);
    assert.ok(fakeShader.uniforms.uFishClock);
    assert.match(fakeShader.vertexShader, /uniform float uFishClock/);
    assert.match(fakeShader.vertexShader, /0\.5 - transformed\.x/);
    assert.match(fakeShader.vertexShader, /transformed\.z \+=/);

    const anchor = creator.scene.objects[0];
    const fishGroup = harness.scene().children.flatMap(g => g.children).find(g => g.userData.instanceId === anchor.instanceId);
    const modelNode = fishGroup.children[0];

    const clockBeforeSwim = fakeShader.uniforms.uFishClock.value;
    harness.draw(66);
    const swimmingDelta = fakeShader.uniforms.uFishClock.value - clockBeforeSwim;
    assert.ok(swimmingDelta > 0);

    // Orientacja głowy (+X lokalnie) podąża za kierunkiem ruchu z płynnym nawrotem.
    const directions = new Set();
    let turning = false;
    for (let i = 2; i <= 260; i++) {
        const previousX = fishGroup.position.x;
        harness.draw(16 + i * 50);
        const dx = fishGroup.position.x - previousX;
        const facingX = Math.cos(modelNode.rotation.y);
        if (Math.abs(facingX) < 0.25) turning = true;
        if (Math.abs(facingX) > 0.85 && Math.abs(dx) > 0.001) {
            assert.equal(Math.sign(facingX), Math.sign(dx));
            directions.add(Math.sign(dx));
        }
    }
    assert.deepEqual(directions, new Set([-1, 1]));
    assert.ok(turning);

    // Ryba bez strefy (stoi spokojnie, prędkość = 0) ma mniejszą częstotliwość fali niż płynąca.
    creator.bundle.simulationFacts = [];
    creator.updateSimulation();
    stage.refresh();
    const clockBeforeIdle = fakeShader.uniforms.uFishClock.value;
    harness.draw(16 + 261 * 50);
    const idleDelta = fakeShader.uniforms.uFishClock.value - clockBeforeIdle;
    assert.ok(idleDelta > 0);
    assert.ok(swimmingDelta > idleDelta);

    // Przy prefers-reduced-motion fala jest wyłączona (poza bez fali).
    harness.reduced.matches = true;
    harness.reduced.dispatchEvent(new Event('change'));
    stage.refresh();
    harness.draw(16 + 262 * 50);
    assert.equal(fakeShader.uniforms.uFishClock.value, 0);

    // W eksporcie PNG poza jest bez fali, a podpis zawiera „model ze zdjęcia”.
    harness.reduced.matches = false;
    harness.reduced.dispatchEvent(new Event('change'));
    stage.refresh();
    harness.draw(16 + 263 * 50);
    harness.draw(16 + 264 * 50);
    assert.ok(fakeShader.uniforms.uFishClock.value > 0);

    clockDuringRender = -1;
    await stage.downloadPng();
    assert.equal(stage.pngStatus, 'Kadr PNG jest gotowy.');
    assert.equal(clockDuringRender, 0);
    assert.match(harness.drawnLines.join('\n'), /Jan Kowalski · Sesja · CC BY 4\.0 · model ze zdjęcia/);
});
