import { cardPosition, CYLINDER_FRONT_ARC, dimensions, swimmingZone } from './creator/stage3d/layout.js';
import { backdropLabels, groundLabels, insideFloor, reconcileScene, SCENE_VERSION, sceneGeometry, sceneTank, unsupportedScene } from './creator/scene-layout.js';
import { ambiguousSimulationConditions, periodLabels, simulationConstraints, simulationFields, simulationReason, simulationValue } from './creator/simulation.js';
import { decodeSharedSet, encodeSharedSet } from './creator/shared-set.js';
import {
    calculateVolume,
    checkCompatibility,
    filterFlora,
    rankFauna,
    recommendCare,
    recommendEquipment,
    simulatePlan,
    trimSimulationText,
} from './creator/engine.js';

const STORAGE_KEY = 'aikwarium.creator.v1';
const SAVE_DEBOUNCE_MS = 250;

const POLISH_FOLD_MAP = {
    ą: 'a', ć: 'c', ę: 'e', ł: 'l', ń: 'n', ó: 'o', ś: 's', ź: 'z', ż: 'z',
    Ą: 'a', Ć: 'c', Ę: 'e', Ł: 'l', Ń: 'n', Ó: 'o', Ś: 's', Ź: 'z', Ż: 'z',
    ø: 'o', Ø: 'o',
};

const AREA_LABELS = {
    fauna: 'Fauna',
    flora: 'Flora',
    equipment: 'Sprzęt',
    care: 'Pielęgnacja',
    decorations: 'Dekoracje',
};

const CHECK_LABELS = {
    tank_too_small: 'Pasmo wielkości zbiornika',
    tank_type: 'Typ zbiornika',
    temperature_pair: 'Temperatura (pary gatunków)',
    temperature_tank: 'Temperatura wobec ustawień zbiornika',
    ph_pair: 'pH (pary gatunków)',
    ph_tank: 'pH wobec ustawień zbiornika',
    temperament: 'Etykiety temperamentu',
    co2_missing: 'CO₂ roślin a sprzęt zbiornika',
};

const CHECK_UNITS = {
    temperature_pair: 'par',
    ph_pair: 'par',
};

function foldText(text) {
    return String(text ?? '')
        .replace(/[ąćęłńóśźżĄĆĘŁŃÓŚŹŻøØ]/g, (ch) => POLISH_FOLD_MAP[ch] ?? ch)
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

function toNullableNumber(value) {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    if (typeof value === 'number') {
        return Number.isFinite(value) ? value : null;
    }
    const normalized = String(value).trim().replace(',', '.');
    if (normalized === '') {
        return null;
    }
    const num = Number(normalized);

    return Number.isFinite(num) ? num : null;
}

function clamp(value, min, max) {
    return Math.min(max, Math.max(min, value));
}

function defaultTank() {
    return {
        mode: 'band',
        sizeBand: 'medium',
        type: 'Ogólne / Towarzyskie',
        liters: null,
        shape: 'cuboid',
        length: null,
        width: null,
        height: null,
        diameter: null,
        deduct: null,
        tempBand: null,
        phBand: null,
    };
}

export function sanitizeDraft(raw) {
    if (!raw || typeof raw !== 'object' || raw.schema !== 1) {
        return null;
    }

    const baseTank = defaultTank();
    const rawTank = raw.tank && typeof raw.tank === 'object' ? raw.tank : {};
    const mode = ['band', 'liters', 'dimensions'].includes(rawTank.mode) ? rawTank.mode : baseTank.mode;
    const shape = ['cuboid', 'cylinder'].includes(rawTank.shape) ? rawTank.shape : baseTank.shape;

    const tank = {
        mode,
        sizeBand: typeof rawTank.sizeBand === 'string' && rawTank.sizeBand !== '' ? rawTank.sizeBand : baseTank.sizeBand,
        type: typeof rawTank.type === 'string' && rawTank.type !== '' ? rawTank.type : baseTank.type,
        liters: toNullableNumber(rawTank.liters),
        shape,
        length: toNullableNumber(rawTank.length),
        width: toNullableNumber(rawTank.width),
        height: toNullableNumber(rawTank.height),
        diameter: toNullableNumber(rawTank.diameter),
        deduct: toNullableNumber(rawTank.deduct),
        tempBand: typeof rawTank.tempBand === 'string' && rawTank.tempBand !== '' ? rawTank.tempBand : null,
        phBand: typeof rawTank.phBand === 'string' && rawTank.phBand !== '' ? rawTank.phBand : null,
    };

    const validAreas = new Set(Object.keys(AREA_LABELS));
    const seenKeys = new Set();
    const items = [];
    if (Array.isArray(raw.items)) {
        for (const entry of raw.items) {
            if (!entry || typeof entry !== 'object') {
                continue;
            }
            const area = validAreas.has(entry.area) ? entry.area : null;
            const id = typeof entry.id === 'string' ? entry.id.trim() : '';
            const qty = clamp(Math.floor(Number(entry.qty) || 0), 0, 9999);
            if (!area || id === '' || qty <= 0) {
                continue;
            }
            const key = `${area}:${id}`;
            if (seenKeys.has(key)) {
                continue;
            }
            seenKeys.add(key);
            items.push({ area, id, qty });
        }
    }

    const rawStep = Math.floor(Number(raw.step) || 1);

    return {
        batchId: typeof raw.batchId === 'number' && Number.isFinite(raw.batchId) ? raw.batchId : null,
        planRevision: typeof raw.planRevision === 'string' ? raw.planRevision : null,
        step: clamp(rawStep, 1, 6),
        planName: typeof raw.planName === 'string' ? raw.planName : '',
        offersCity: typeof raw.offersCity === 'string' ? raw.offersCity : null,
        tank,
        items,
        scene_layout: raw.scene_layout ?? null,
    };
}

function draftKey(planId) {
    return planId == null ? STORAGE_KEY : STORAGE_KEY + '.plan.' + planId;
}

function readStoredDraft(planId) {
    try {
        return window.localStorage.getItem(draftKey(planId));
    } catch {
        return null;
    }
}

function writeStoredDraft(planId, snapshot) {
    try {
        window.localStorage.setItem(draftKey(planId), snapshot);
        return true;
    } catch {
        return false;
    }
}

function removeStoredDraft(planId, snapshot) {
    try {
        const key = draftKey(planId);
        if (window.localStorage.getItem(key) === snapshot) {
            window.localStorage.removeItem(key);
        }
    } catch {
        // Ignorujemy brak dostępu do localStorage.
    }
}

export function aquariumCreator(config = {}) {
    return {
        config,
        bundle: null,
        loading: Boolean(config.hasCatalog),
        loadError: false,
        step: 1,
        planName: '',
        tank: defaultTank(),
        items: [],
        sceneLayout: null,
        backdropLabels,
        get backdrop() { return this.scene?.backdrop ?? { kind: 'clear', sides: false }; },
        get foilShoppingLabel() {
            const { kind, sides } = this.backdrop;
            if (kind === 'clear') return null;
            const { width, height, depth, cylinder, measured } = dimensions(this.tank);
            const colour = { black: 'czarna', navy: 'granatowa', frosted: 'mleczna' }[kind];
            const rear = cylinder ? width / 2 * (sides ? 2 * Math.PI - CYLINDER_FRONT_ARC : Math.PI) : width;
            return 'Folia tła akwarium — ' + colour + ', ' + (measured
                ? Number(rear.toFixed(1)) + ' × ' + height + ' cm' + (sides && !cylinder ? ' + 2 × (' + depth + ' × ' + height + ' cm)' : '')
                : 'wymiary — brak danych');
        },
        get shoppingQuantityLabel() {
            const foil = this.foilShoppingLabel ? 1 : 0;
            return (this.totalSelectedSpecies + foil) + ' poz. (' + (this.totalSelectedUnits + foil) + ' szt.)';
        },
        openedPlanId: config.initialPlan?.id ?? null,
        planRevision: config.initialPlan?.revision ?? null,
        draftConflict: false,
        storedDraftSnapshot: null,
        draftStorageConflict: false,
        unsupportedStoredLayout: false,
        loadedDraftBatchId: null,
        draftStatusNote: null,
        incomingSet: null,
        sharedUrl: '',
        shareStatus: '',
        clearConfirmOpen: false,
        saveTimer: null,

        offersCity: config.userCity ?? '',
        offersLoading: false,
        offersError: null,
        authDraftError: null,
        offersResult: null,
        offersStale: false,
        citiesLoading: false,
        citiesError: false,

        cartPending: false,
        cartFeedback: null,
        cartError: null,

        watchPendingKeys: {},
        watchedKeys: {},
        watchErrors: {},

        planSaving: false,
        saveError: null,
        saveCode: null,
        draftPlans: Array.isArray(config.existingDraftPlans) ? [...config.existingDraftPlans] : [],
        savedPlan: null,
        actionPromptNote: null,

        converting: false,
        convertError: null,
        convertedTank: null,

        steps: [
            { id: 1, label: 'Zbiornik', area: null },
            { id: 2, label: 'Ryby i bezkręgowce', area: 'fauna' },
            { id: 3, label: 'Rośliny', area: 'flora' },
            { id: 4, label: 'Sprzęt i dekoracje', area: 'equipment' },
            { id: 5, label: 'Pielęgnacja', area: 'care' },
            { id: 6, label: 'Lista zakupów', area: null },
        ],

        faunaFilters: {
            query: '',
            zone: null,
            kind: null,
            compatOnly: false,
        },
        floraFilters: {
            query: '',
            plantZone: '',
            difficulty: '',
            co2: '',
        },
        equipmentSection: 'equipment',
        equipmentFilters: {
            query: '',
            category: 'Filtracja',
        },
        careFilters: {
            query: '',
            group: 'start',
        },

        recordsByKey: {},
        volumeResult: { valid: true, errors: {}, grossLiters: 175, netLiters: null, savedLiters: 175, bandLiters: 175, sizeBand: 'medium', formulaSteps: [] },
        faunaRanking: { ranked: [], topCount: 1, decidedBy: null, excluded: 0, noData: 0, effectiveFishBand: null, inferredFish: true },
        compatibility: { assessed: false, verdict: 'clear', findings: [], rows: [], unknown: 0, discrepancies: [] },
        faunaCandidateNotes: {},
        equipmentResult: { categories: [], hints: { heating: { status: 'none', text: null, evidence: [] }, co2: { status: 'none', text: null, evidence: [] } }, missingSpecsNote: 'Moc i przepływ: brak danych w bazie — sprawdź na opakowaniu.' },
        careResult: { start: [], feeding: { items: [], domains: [], snailFoodMissing: false, snailFoodNote: null, notes: [] }, plants: [], testing: [], snailFoodMissing: false, snailFoodNote: null },
        floraZones: [],
        floraDifficulties: [],

        async init() {
            if (typeof TextDecoder !== 'function' || typeof Object.hasOwn !== 'function') {
                return;
            }
            this.$el?.setAttribute('data-creator-started', '');
            const plan = this.config.initialPlan;
            this.storedDraftSnapshot = readStoredDraft(this.openedPlanId);
            let stored = null;
            try {
                stored = sanitizeDraft(JSON.parse(this.storedDraftSnapshot));
            } catch {
                // Uszkodzonego szkicu nie można odtworzyć.
            }
            this.unsupportedStoredLayout = unsupportedScene(stored?.scene_layout);
            if (plan?.editable === false || plan?.unsupportedLayout) stored = null;
            this.draftConflict = Boolean(plan && stored && (stored.planRevision === null || stored.planRevision !== this.planRevision));
            const local = this.draftConflict ? null : stored;
            const saved = plan ? sanitizeDraft({
                schema: 1,
                planName: plan.name,
                tank: { ...plan.tank, ...sceneTank(plan.scene_layout) },
                items: plan.items,
                scene_layout: plan.scene_layout,
            }) : null;
            const draft = local ?? saved;
            if (draft) {
                this.step = draft.step;
                this.planName = draft.planName;
                this.tank = draft.tank;
                this.items = draft.items;
                this.offersCity = draft.offersCity ?? this.offersCity;
                this.sceneLayout = draft.scene_layout ?? saved?.scene_layout ?? null;
                if (local && saved?.scene_layout && local.scene_layout === null && local.tank.mode === plan.tank.mode
                    && local.tank.liters === plan.tank.liters) {
                    this.tank = { ...local.tank, ...sceneTank(saved.scene_layout) };
                }
                this.loadedDraftBatchId = draft.batchId;
                this.syncScene(0, this.sceneLayout ?? { version: 1 });
            }

            const urlParams = new URLSearchParams(window.location.search);
            const returnAction = plan || urlParams.has('zestaw') ? null : (this.config.initialAction || urlParams.get('akcja'));
            const returningToShopping = this.config.shopping && returnAction === 'zakupy';
            if (returnAction === 'zapisz' || returningToShopping) {
                this.step = 6;
            }

            if (!this.config.hasCatalog || !this.config.bundleUrl) {
                this.loading = false;

                return;
            }

            await this.loadBundle();

            if (returnAction === 'zapisz') {
                if (window.history && typeof window.history.replaceState === 'function') {
                    window.history.replaceState({}, '', window.location.pathname);
                }
                if (this.config.isAuthenticated && !this.config.needsConsents && this.config.canPlan) {
                    if (this.planName.trim() !== '') {
                        await this.savePlan();
                    } else {
                        this.actionPromptNote = 'Zalogowano pomyślnie. Wpisz nazwę planu poniżej i kliknij „Zapisz plan na koncie”.';
                        this.$nextTick(() => {
                            document.getElementById('creator-step6-plan-name')?.focus();
                        });
                    }
                }
            }

            if (this.step === 6) {
                this.loadCities();
                this.maybeAutoFetchOffers();
                if (returningToShopping) {
                    window.history.replaceState({}, '', window.location.pathname);
                    this.$nextTick(() => this.focusStepHeading(6));
                }
            }
        },

        async loadBundle() {
            this.loading = true;
            this.loadError = false;

            try {
                const response = await fetch(this.config.bundleUrl, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const data = await response.json();
                this.bundle = data;

                const index = {};
                const searchFields = {
                    fauna: (rec) => [rec.name, rec.latin, rec.id],
                    flora: (rec) => [rec.name, rec.latin, rec.id],
                    equipment: (rec) => [rec.name, rec.producer, rec.brand, rec.kind, rec.id],
                    care: (rec) => [rec.name, rec.producer, rec.brand, rec.taskKind, rec.domain, rec.id],
                    decorations: (rec) => [rec.name, rec.kind, rec.id],
                };
                for (const area of Object.keys(AREA_LABELS)) {
                    const fieldsFor = searchFields[area];
                    for (const rec of data[area] ?? []) {
                        if (!rec.search && fieldsFor) {
                            rec.search = foldText(fieldsFor(rec).filter(Boolean).join(' '));
                        }
                        index[`${area}:${rec.id}`] = rec;
                    }
                }
                this.recordsByKey = index;

                const floraZonesSet = new Set();
                const floraDiffSet = new Set();
                for (const rec of data.flora ?? []) {
                    if (rec.plantZone) {
                        floraZonesSet.add(rec.plantZone);
                    }
                    if (rec.difficulty) {
                        floraDiffSet.add(rec.difficulty);
                    }
                }
                this.floraZones = [...floraZonesSet];
                this.floraDifficulties = [...floraDiffSet];

                if (data.rules?.equipmentCategories?.length && !data.rules.equipmentCategories.includes(this.equipmentFilters.category)) {
                    this.equipmentFilters.category = data.rules.equipmentCategories[0];
                }

                const types = data.dicts?.tankTypes ?? [];
                if (types.length > 0 && !types.includes(this.tank.type)) {
                    this.tank.type = types.includes('Ogólne / Towarzyskie') ? 'Ogólne / Towarzyskie' : types[0];
                }

                this.recompute();

                const unknownCount = this.unknownItemsCount;
                if (this.loadedDraftBatchId !== null && data.batchId !== null && this.loadedDraftBatchId !== data.batchId) {
                    if (unknownCount > 0) {
                        this.draftStatusNote = `Katalog został zaktualizowany. Liczba pozycji ze szkicu spoza aktualnego katalogu: ${unknownCount}. Zestaw został przeliczony na nowym pakiecie.`;
                    }
                    if (!new URLSearchParams(window.location.search).has('zestaw')) this.scheduleSave();
                } else if (unknownCount > 0) {
                    this.draftStatusNote = `W szkicu znajduje się ${unknownCount} poz. spoza aktualnego katalogu.`;
                }
                this.readSharedSet();
            } catch {
                this.loadError = true;
            } finally {
                this.loading = false;
            }
        },

        readSharedSet() {
            const tokens = new URLSearchParams(window.location.search).getAll('zestaw');
            if (!tokens.length) return;
            const incoming = tokens.length === 1 && !this.config.initialPlan
                ? decodeSharedSet(tokens[0], this.bundle, this.recordsByKey, this.config.shareLimits)
                : null;
            if (!incoming) {
                this.shareStatus = 'Nie można otworzyć zestawu. Link jest uszkodzony, za długi albo pochodzi z nieobsługiwanej wersji kreatora lub partii katalogu.';
                return;
            }
            this.incomingSet = { ...incoming, draftSnapshot: this.storedDraftSnapshot };
            if (this.storedDraftSnapshot === null) this.acceptSharedSet(false);
        },

        dismissSharedSet(focus = true) {
            const url = new URL(window.location.href);
            url.searchParams.delete('zestaw');
            window.history.replaceState(window.history.state, '', url);
            this.incomingSet = null;
            if (focus) this.$nextTick(() => this.$refs.shareButton?.focus());
        },

        acceptSharedSet(focus = true) {
            if (!this.incomingSet || this.openedPlanId !== null || this.planSaving) return;
            if (this.saveTimer) {
                window.clearTimeout(this.saveTimer);
                this.saveTimer = null;
            }
            const { tank, items, layout, draftSnapshot } = this.incomingSet;
            if (readStoredDraft(this.openedPlanId) !== draftSnapshot) {
                this.draftStorageConflict = true;
                this.dismissSharedSet(focus);
                return;
            }
            const snapshot = JSON.stringify({
                ...JSON.parse(this.draftSnapshot()), step: 1, planName: '', offersCity: null, tank, items, scene_layout: layout,
            });
            if (!writeStoredDraft(this.openedPlanId, snapshot)) {
                this.shareStatus = 'Nie udało się zapisać zestawu w tej przeglądarce. Spróbuj ponownie.';
                return;
            }
            this.storedDraftSnapshot = snapshot;
            this.unsupportedStoredLayout = false;
            this.dismissSharedSet(focus);
            this.step = 1;
            this.planName = '';
            this.offersCity = this.config.userCity ?? '';
            this.tank = tank;
            this.items = items;
            this.sceneLayout = layout;
            this.loadedDraftBatchId = this.bundle.batchId;
            this.draftStatusNote = null;
            this.sharedUrl = '';
            this.historyPast = [];
            this.historyFuture = [];
            this.simulationInitial = { tank: {} };
            this.simulationConditions = {};
            this.simulationObservations = {};
            this.simulationEnds = {};
            this.invalidateOffers();
            this.recompute();
            this.shareStatus = 'Wczytano udostępniony zestaw.';
        },

        async shareSet() {
            if (this.layoutUnsupported) return;
            const url = new URL(window.location.pathname, window.location.origin);
            const draft = JSON.parse(this.draftSnapshot());
            const geometry = sceneGeometry(draft.tank);
            for (const field of ['liters', 'length', 'width', 'height', 'diameter', 'deduct']) {
                draft.tank[field] = geometry[field] ?? null;
            }
            draft.tank.shape = geometry.shape;
            const token = encodeSharedSet(draft);
            this.sharedUrl = '';
            if (!decodeSharedSet(token, this.bundle, this.recordsByKey, this.config.shareLimits)) {
                this.shareStatus = token.length > this.config.shareLimits.length
                    ? 'Zestaw jest za duży, aby udostępnić go jednym linkiem.'
                    : 'Nie można utworzyć linku. Sprawdź wymiary, litraż i pozycje spoza aktualnego katalogu.';
                return;
            }
            url.searchParams.set('zestaw', token);
            this.sharedUrl = url.href;
            try {
                await navigator.clipboard.writeText(this.sharedUrl);
                this.shareStatus = 'Link skopiowany.';
            } catch {
                this.shareStatus = 'Skopiuj link z pola poniżej.';
            }
        },

        onTankChange() {
            this.recompute();
            this.scheduleSave();
        },

        recompute() {
            if (!this.bundle) {
                return;
            }

            const vol = calculateVolume(
                {
                    mode: this.tank.mode,
                    sizeBand: this.tank.sizeBand,
                    liters: this.tank.liters,
                    shape: this.tank.shape,
                    length: this.tank.length,
                    width: this.tank.width,
                    height: this.tank.height,
                    diameter: this.tank.diameter,
                    deduct: this.tank.deduct,
                },
                this.bundle.rules,
            );
            this.volumeResult = vol;
            this.syncScene();

            const activeSizeBand = this.tank.mode === 'band'
                ? this.tank.sizeBand
                : (vol.valid ? vol.sizeBand : null);

            if (this.tank.mode !== 'band' && vol.valid && vol.sizeBand) {
                this.tank.sizeBand = vol.sizeBand;
            }

            const tankContext = {
                sizeBand: activeSizeBand,
                type: this.tank.type,
                tempBand: this.tank.tempBand,
                phBand: this.tank.phBand,
            };

            this.faunaRanking = rankFauna(this.bundle, tankContext);
            this.compatibility = checkCompatibility(this.bundle, tankContext, this.items);
            this.equipmentResult = recommendEquipment(this.bundle, tankContext, this.items);
            this.careResult = recommendCare(this.bundle, this.items);

            const notes = {};
            const hasStockOrWater = this.selectedCountForArea('fauna') > 0
                || this.selectedCountForArea('flora') > 0
                || Boolean(this.tank.tempBand)
                || Boolean(this.tank.phBand)
                || Boolean(activeSizeBand);

            if (hasStockOrWater) {
                for (const rec of this.bundle.fauna ?? []) {
                    const check = checkCompatibility(this.bundle, tankContext, this.items, { area: 'fauna', id: rec.id });
                    const relevantFindings = check.findings.filter((f) => {
                        if (f.check === 'temperament') {
                            return false;
                        }
                        if (f.check === 'tank_too_small' && f.severity === 'info') {
                            return false;
                        }

                        return f.severity === 'warning' || f.severity === 'conflict';
                    });
                    const discrepancies = check.discrepancies ?? [];
                    notes[rec.id] = {
                        hasWarning: relevantFindings.length > 0 || discrepancies.length > 0,
                        findings: relevantFindings,
                        discrepancies,
                    };
                }
            }
            this.faunaCandidateNotes = notes;
        },

        scheduleSave() {
            if (this.saveTimer) {
                window.clearTimeout(this.saveTimer);
            }
            this.saveTimer = window.setTimeout(() => {
                this.saveTimer = null;
                this.persistNow();
            }, SAVE_DEBOUNCE_MS);
        },

        persistNow() {
            return !this.planReadOnly && this.persistDraft(this.draftSnapshot());
        },

        continueToAuth(url) {
            if (this.persistNow()) {
                this.authDraftError = null;
                window.location.assign(url);
                return;
            }
            this.authDraftError = this.draftStorageConflict
                ? 'Szkic zmienił się w innej karcie. Odśwież stronę, aby wczytać aktualną wersję.'
                : this.planReadOnly
                    ? 'Ten szkic jest tylko do odczytu. Nie można zapisać go przed przejściem dalej.'
                    : 'Nie udało się zapisać szkicu w tej przeglądarce. Sprawdź ustawienia zapisu danych witryn i spróbuj ponownie.';
            this.$nextTick(() => this.$refs.authDraftError.focus());
        },

        draftChangedInStorage() {
            if (readStoredDraft(this.openedPlanId) !== this.storedDraftSnapshot) {
                this.draftStorageConflict = true;
            }
            return this.draftStorageConflict;
        },

        persistDraft(snapshot) {
            if (this.unsupportedStoredLayout || this.draftChangedInStorage() || !writeStoredDraft(this.openedPlanId, snapshot)) {
                return false;
            }
            this.storedDraftSnapshot = snapshot;
            return true;
        },

        draftSnapshot() {
            return JSON.stringify({
                schema: 1,
                planRevision: this.planRevision,
                batchId: this.bundle?.batchId ?? this.loadedDraftBatchId ?? null,
                step: this.step,
                planName: this.planName,
                offersCity: this.offersCity,
                tank: {
                    mode: this.tank.mode,
                    sizeBand: this.tank.sizeBand,
                    type: this.tank.type,
                    liters: toNullableNumber(this.tank.liters),
                    shape: this.tank.shape,
                    length: toNullableNumber(this.tank.length),
                    width: toNullableNumber(this.tank.width),
                    height: toNullableNumber(this.tank.height),
                    diameter: toNullableNumber(this.tank.diameter),
                    deduct: toNullableNumber(this.tank.deduct),
                    tempBand: this.tank.tempBand,
                    phBand: this.tank.phBand,
                },
                items: this.items.map((item) => ({
                    area: item.area,
                    id: item.id,
                    qty: item.qty,
                })),
                scene_layout: this.sceneLayout,
            });
        },

        clearDraft() {
            if (this.saveTimer) {
                window.clearTimeout(this.saveTimer);
                this.saveTimer = null;
            }
            if (this.draftChangedInStorage()) {
                this.clearConfirmOpen = false;
                return;
            }
            this.historyPast = [];
            this.historyFuture = [];
            removeStoredDraft(this.openedPlanId, this.storedDraftSnapshot);
            this.storedDraftSnapshot = null;
            this.unsupportedStoredLayout = false;
            if (this.openedPlanId !== null) {
                window.location.reload();
                return;
            }
            this.editToday();
            this.planName = '';
            this.tank = defaultTank();
            this.items = [];
            this.simulationInitial = { tank: {} };
            this.simulationConditions = {};
            this.simulationObservations = {};
            this.simulationEnds = {};
            this.sceneLayout = null;
            this.loadedDraftBatchId = null;
            this.draftStatusNote = null;
            this.clearConfirmOpen = false;
            this.faunaFilters = { query: '', zone: null, kind: null, compatOnly: false };
            this.floraFilters = { query: '', plantZone: '', difficulty: '', co2: '' };
            this.equipmentFilters = {
                query: '',
                category: this.bundle?.rules?.equipmentCategories?.[0] ?? 'Filtracja',
            };
            this.careFilters = { query: '', group: 'start' };
            this.invalidateOffers();
            this.offersResult = null;
            this.offersError = null;
            this.authDraftError = null;
            this.offersStale = false;
            this.cartFeedback = null;
            this.cartError = null;
            this.watchErrors = {};
            this.saveError = null;
            this.saveCode = null;
            this.savedPlan = null;
            this.actionPromptNote = null;
            this.convertError = null;
            this.convertedTank = null;
            this.recompute();
            this.goToStep(1);
        },

        get extendedStage() {
            return Boolean(this.config.extended && this.config.stage3d);
        },

        get layoutUnsupported() {
            return Boolean(this.config.initialPlan?.unsupportedLayout || this.unsupportedStoredLayout || unsupportedScene(this.sceneLayout));
        },

        get planReadOnly() {
            return this.layoutUnsupported || this.config.initialPlan?.editable === false || Boolean(this.convertedTank);
        },

        syncScene(autoAnchorLimit = this.config.sceneAutoAnchors, layout = this.sceneLayout) {
            if (!this.extendedStage || this.layoutUnsupported) return;
            const tank = Object.fromEntries(Object.entries(this.tank).map(([field, value]) => [
                field, ['liters', 'length', 'width', 'height', 'diameter', 'deduct'].includes(field) ? toNullableNumber(value) : value,
            ]));
            const geometry = sceneGeometry(tank);
            this.sceneLayout = reconcileScene(layout, geometry, this.items, autoAnchorLimit, line =>
                ['fauna', 'flora', 'decorations'].includes(line.area)
                && this.recordsByKey[line.area + ':' + line.id]?.kind !== 'Podłoża');
        },

        removeWithdrawnItems() {
            if (!this.bundle) {
                return;
            }
            this.editToday();
            this.items = this.items.filter((item) => Boolean(this.recordsByKey[`${item.area}:${item.id}`]));
            this.draftStatusNote = null;
            this.invalidateOffers();
            this.recompute();
            this.scheduleSave();
        },

        goToStep(nextStep, focusId) {
            const target = clamp(Math.floor(Number(nextStep) || 1), 1, 6);
            const focus = () => {
                if (this.step !== target) return;
                const field = focusId && document.getElementById(focusId);
                if (field) field.focus();
                else this.focusStepHeading(target);
            };
            if (target === this.step) {
                focus();
                if (target === 6) {
                    this.loadCities();
                    this.maybeAutoFetchOffers();
                }

                return;
            }

            const apply = () => {
                this.step = target;
                this.scheduleSave();
                if (target === 6) {
                    this.loadCities();
                    this.maybeAutoFetchOffers();
                }
            };

            const reduceMotion = !window.matchMedia('(prefers-reduced-motion: no-preference)').matches;
            if (typeof document.startViewTransition === 'function' && !reduceMotion) {
                try {
                    const transition = document.startViewTransition(() => {
                        apply();

                        return this.$nextTick();
                    });
                    transition.finished.then(focus, focus);

                    return;
                } catch {
                    // Fallback synchroniczny, jeśli przeglądarka przerwie przejście.
                }
            }

            apply();
            this.$nextTick(focus);
        },

        focusStepHeading(stepNumber) {
            const heading = this.$refs[`stepHeading${stepNumber}`];
            if (heading && typeof heading.focus === 'function') {
                heading.focus({ preventScroll: false });
            }
        },

        setMode(mode) {
            this.tank.mode = mode;
            this.onTankChange();
        },

        selectBand(code) {
            this.tank.mode = 'band';
            this.tank.sizeBand = code;
            this.onTankChange();
        },

        selectType(type) {
            this.tank.type = type;
            this.onTankChange();
        },

        toggleTempBand(code) {
            this.tank.tempBand = this.tank.tempBand === code ? null : code;
            this.onTankChange();
        },

        togglePhBand(code) {
            this.tank.phBand = this.tank.phBand === code ? null : code;
            this.onTankChange();
        },

        qtyOf(area, id) {
            const found = this.items.find((i) => i.area === area && i.id === id);

            return found ? found.qty : 0;
        },

        historyPast: [],
        historyFuture: [],
        editSnapshot() {
            const { objects, backdrop, ground } = this.sceneLayout;
            return JSON.stringify({ items: this.items, objects, backdrop, ground });
        },
        rememberEdit() {
            if (!this.extendedStage || !this.sceneLayout) return;
            this.historyPast.push(this.editSnapshot());
            this.historyFuture = [];
        },
        restoreEdit(from, to) {
            if (!from.length) return;
            to.push(this.editSnapshot());
            const state = JSON.parse(from.pop());
            if (JSON.stringify(this.items) !== JSON.stringify(state.items)) this.invalidateOffers();
            this.items = state.items;
            this.sceneLayout.objects = state.objects;
            if (this.sceneLayout.version === SCENE_VERSION) {
                this.sceneLayout.backdrop = state.backdrop ?? { kind: 'clear', sides: false };
                this.sceneLayout.ground = state.ground ?? 'sand';
            }
            this.recompute();
            this.persistNow();
        },
        setQty(area, id, qty, placement) {
            const nextQty = Math.max(0, Math.min(9999, Math.floor(Number(qty) || 0)));
            if (nextQty === this.qtyOf(area, id)) return;
            this.editToday();
            this.rememberEdit();
            const idx = this.items.findIndex((i) => i.area === area && i.id === id);
            if (nextQty === 0) {
                if (idx !== -1) {
                    this.items.splice(idx, 1);
                }
            } else if (idx !== -1) {
                this.items[idx].qty = nextQty;
            } else {
                this.items.push({ area, id, qty: nextQty });
            }
            this.invalidateOffers();
            this.recompute();
            if (placement && this.scene) {
                const anchors = this.scene.objects.filter(object => object.area === area && object.catalogId === id);
                const anchor = anchors.at(-1);
                if (anchor && !placement.previous.has(anchor.instanceId)) {
                    Object.assign(anchor, { x: placement.x, z: placement.z });
                    placement.id = anchor.instanceId;
                }
            }
            this.scheduleSave();
        },

        stepQty(area, id, delta) {
            this.setQty(area, id, this.qtyOf(area, id) + delta);
        },

        selectedCountForArea(area) {
            return this.items.filter((i) => i.area === area).length;
        },

        selectedTotalUnitsForArea(area) {
            return this.items
                .filter((i) => i.area === area)
                .reduce((sum, i) => sum + i.qty, 0);
        },

        get totalSelectedSpecies() {
            return this.items.length;
        },

        get totalSelectedUnits() {
            return this.items.reduce((sum, i) => sum + i.qty, 0);
        },

        get searchMinChars() {
            return this.bundle?.rules?.searchMinChars ?? 3;
        },

        isSearchTooShort(query) {
            const folded = foldText(query);

            return folded.length > 0 && folded.length < this.searchMinChars;
        },

        effectiveQuery(query) {
            const folded = foldText(query);

            return folded.length >= this.searchMinChars ? folded : '';
        },

        get activeTankBand() {
            const code = this.tank.mode === 'band'
                ? this.tank.sizeBand
                : (this.volumeResult.valid ? this.volumeResult.sizeBand : null);
            if (!code || !this.bundle) {
                return null;
            }

            return (this.bundle.dicts?.tankBands ?? []).find((b) => b.code === code) ?? null;
        },

        get displayVolumeText() {
            if (this.tank.mode === 'band') {
                const band = this.activeTankBand;

                return band ? `ok. ${band.volume} l (${band.label})` : 'Wybierz pasmo';
            }
            if (!this.volumeResult.valid) {
                return 'Uzupełnij poprawne dane';
            }
            const band = this.activeTankBand;
            const liters = this.volumeResult.savedLiters;

            return band ? `${liters} l · ${band.label}` : `${liters} l`;
        },

        get filteredFauna() {
            if (!this.bundle) {
                return [];
            }

            const q = this.effectiveQuery(this.faunaFilters.query);
            const zoneFilter = this.faunaFilters.zone;
            const kindFilter = this.faunaFilters.kind;
            const compatOnly = this.faunaFilters.compatOnly;

            return this.faunaRanking.ranked
                .map((rankedItem) => {
                    const record = this.recordsByKey[`fauna:${rankedItem.id}`];
                    if (!record) {
                        return null;
                    }

                    return { ...record, percent: rankedItem.percent };
                })
                .filter((record) => {
                    if (!record) {
                        return false;
                    }
                    if (zoneFilter !== null && record.zone !== zoneFilter) {
                        return false;
                    }
                    if (kindFilter !== null && record.kind !== kindFilter) {
                        return false;
                    }
                    if (compatOnly && this.faunaCandidateNotes[record.id]?.hasWarning) {
                        return false;
                    }
                    if (q !== '' && !(record.search ?? '').includes(q)) {
                        return false;
                    }

                    return true;
                });
        },

        get filteredFlora() {
            if (!this.bundle) {
                return [];
            }

            return filterFlora(
                this.bundle,
                {
                    sizeBand: this.activeTankBand?.code ?? null,
                    type: this.tank.type,
                },
                {
                    plantZone: this.floraFilters.plantZone || null,
                    difficulty: this.floraFilters.difficulty || null,
                    co2: this.floraFilters.co2 || null,
                    query: this.effectiveQuery(this.floraFilters.query),
                },
            );
        },

        get activeEquipmentCategory() {
            const categories = this.equipmentResult.categories ?? [];
            const selected = categories.find((c) => c.category === this.equipmentFilters.category);

            return selected ?? categories[0] ?? null;
        },

        get filteredEquipmentItems() {
            const cat = this.activeEquipmentCategory;
            if (!cat) {
                return [];
            }
            const q = this.effectiveQuery(this.equipmentFilters.query);
            if (q === '') {
                return cat.items;
            }

            return cat.items.filter((item) => (item.search ?? '').includes(q));
        },

        get filteredCareItems() {
            if (!this.bundle) {
                return [];
            }

            let list = [];
            const group = this.careFilters.group;
            if (group === 'start') {
                list = this.careResult.start ?? [];
            } else if (group === 'feeding') {
                list = this.careResult.feeding?.items ?? [];
            } else if (group === 'plants') {
                list = this.careResult.plants ?? [];
            } else if (group === 'testing') {
                list = this.careResult.testing ?? [];
            } else {
                list = this.bundle.care ?? [];
            }

            const q = this.effectiveQuery(this.careFilters.query);
            if (q === '') {
                return list;
            }

            return list.filter((item) => (item.search ?? '').includes(q));
        },

        get withdrawnItems() {
            if (!this.bundle) {
                return [];
            }

            return this.items.filter((item) => !this.recordsByKey[`${item.area}:${item.id}`]);
        },

        get unknownItemsCount() {
            return Math.max(this.compatibility.unknown ?? 0, this.withdrawnItems.length);
        },

        get groupedSelectedItems() {
            return Object.keys(AREA_LABELS).map((area) => ({
                area,
                label: AREA_LABELS[area],
                items: this.items
                    .filter((item) => item.area === area)
                    .map((item) => {
                        const rec = this.recordsByKey[`${area}:${item.id}`] ?? null;

                        return {
                            area,
                            id: item.id,
                            qty: item.qty,
                            known: rec !== null,
                            name: rec?.name ?? item.id,
                            latin: rec?.latin ?? null,
                            meta: rec ? this.itemMetaText(area, rec) : 'Pozycja spoza aktualnego katalogu',
                            thumb: rec?.thumb ?? null,
                        };
                    }),
            })).filter((group) => group.items.length > 0);
        },

        get flatSelectedItems() {
            return this.groupedSelectedItems.flatMap((group) => group.items.map((item) => ({
                ...item,
                groupLabel: group.label,
            })));
        },

        get compatibilityVerdictLabel() {
            if (this.selectedCountForArea('fauna') === 0 && this.selectedCountForArea('flora') === 0) {
                return 'Dodaj gatunki, aby zobaczyć porównanie';
            }

            return this.compatibility.verdict === 'clear'
                ? 'Porównanie wpisów katalogu'
                : 'Różnice w danych katalogowych';
        },

        get visibleFindings() {
            return (this.compatibility.findings ?? []).filter((f) => f.check !== 'temperament');
        },

        get temperamentFindingsCount() {
            return (this.compatibility.findings ?? []).filter((f) => f.check === 'temperament').length;
        },

        simulationInitial: { tank: {} },
        simulationConditions: {},
        simulationObservations: {},
        simulationEnds: {},
        simulationRows: [],
        simulationResults: {},
        simulationStatus: '',
        simulationValue,
        simulationConstraints,
        get batchSimulationFacts() {
            return (this.bundle?.simulationFacts ?? []).filter(fact => fact.batchId === this.bundle.batchId);
        },
        get activeSimulationFacts() {
            const subjects = new Set(['tank', ...this.items.filter(item => item.qty > 0).map(item => item.area + ':' + item.id)]);
            return this.batchSimulationFacts.filter(fact => fact.period === this.scene?.period && subjects.has(fact.subject));
        },
        get simulationFields() {
            return simulationFields(this.activeSimulationFacts, ambiguousSimulationConditions(this.batchSimulationFacts));
        },
        updateSimulation() {
            const facts = this.activeSimulationFacts;
            const conditions = { ...this.simulationConditions };
            for (const key of ambiguousSimulationConditions(this.batchSimulationFacts)) delete conditions[key];
            const plan = { batchId: this.bundle?.batchId, items: this.items, initial: this.simulationInitial,
                conditions, observations: this.simulationObservations, scene_layout: this.scene };
            const byId = new Map(facts.map(fact => [fact.id, fact]));
            const byFeature = new Map();
            for (const fact of facts) {
                const key = fact.subject + ':' + fact.feature;
                if (!byFeature.has(key)) byFeature.set(key, []);
                byFeature.get(key).push(fact);
            }
            const rows = simulatePlan(plan, this.scene?.period, this.bundle?.simulationFacts == null ? null : facts);
            this.simulationRows = rows.map(row => {
                const related = byFeature.get(row.subject + ':' + row.feature) ?? [];
                return { ...row, explanation: simulationReason(row, related, plan.initial[row.subject] ?? {}, plan.conditions, plan.observations),
                    evidence: row.evidence.map(evidence => ({ ...evidence, fact: byId.get(evidence.factId) })) };
            });
            const results = {};
            for (const { subject, feature, value } of rows) {
                (results[subject] ??= {})[feature] = value;
            }
            this.simulationResults = results;
            const covered = rows.filter(row => row.value !== null).length;
            this.simulationStatus = covered || !this.futurePreview
                ? periodLabels[this.scene?.period] + ' · Dane dla ' + covered + ' z ' + rows.length + ' cech.'
                : 'Brak danych dla tego okresu';
        },
        simulationName(subject) {
            return subject === 'tank' ? 'Zbiornik' : (this.recordsByKey[subject]?.name ?? subject);
        },
        simulationGroup(group) {
            if (group === 'conditions') return 'Warunki';
            if (group === 'observations') return 'Pomiary zbiornika';
            return this.simulationName(group) + ' · Stan początkowy';
        },
        simulationInputValue(field) {
            const target = this.simulationTarget(field.group);
            const value = target?.[field.key];
            return target && Object.hasOwn(target, field.key) && typeof value === field.type ? String(value) : '';
        },
        simulationTarget(group) {
            if (group === 'conditions') return this.simulationConditions;
            if (group === 'observations') return this.simulationObservations;
            return this.simulationInitial[group];
        },
        simulationInput(field, value) {
            const target = this.simulationTarget(field.group) ?? (this.simulationInitial[field.group] = {});
            if (value === '') {
                delete target[field.key];
            } else {
                const typed = field.type === 'boolean' ? value === 'true' : field.type === 'number' ? Number(value) : trimSimulationText(value);
                target[field.key] = typed;
            }
        },

        get scene() {
            return this.extendedStage && !this.layoutUnsupported ? this.sceneLayout : null;
        },

        get futurePreview() {
            return Boolean(this.config.simulation && this.scene && this.scene.period !== 'today');
        },

        editToday() {
            if (this.futurePreview) this.scene.period = 'today';
        },

        fishZoneResult(id) {
            return this.simulationResults['fauna:' + id]?.zone;
        },

        get selectedZones() {
            const counts = new Map();
            for (const item of this.items) {
                if (item.area !== 'fauna') continue;
                const label = this.config.simulation
                    ? simulationValue(this.fishZoneResult(item.id))
                    : (this.zoneLabel(this.recordsByKey['fauna:' + item.id]?.zone) ?? 'brak danych');
                counts.set(label, (counts.get(label) ?? 0) + item.qty);
            }

            return [...counts];
        },

        zoneLabel(zoneIdx) {
            if (zoneIdx === null || zoneIdx === undefined || !this.bundle) {
                return null;
            }

            return this.bundle.dicts?.zones?.[zoneIdx] ?? null;
        },

        temperamentLabel(tempIdx) {
            if (tempIdx === null || tempIdx === undefined || !this.bundle) {
                return null;
            }

            return this.bundle.dicts?.temperaments?.[tempIdx] ?? null;
        },

        tempRangeLabel(tempIdx) {
            if (tempIdx === null || tempIdx === undefined || !this.bundle) {
                return null;
            }

            return this.bundle.dicts?.tempBands?.[tempIdx]?.rangeLabel ?? null;
        },

        co2Label(co2Idx) {
            if (co2Idx === null || co2Idx === undefined || !this.bundle) {
                return null;
            }

            return this.bundle.dicts?.co2Needs?.[co2Idx] ?? null;
        },

        checkLabel(checkCode) {
            return CHECK_LABELS[checkCode] ?? checkCode;
        },

        checkUnit(checkCode) {
            return CHECK_UNITS[checkCode] ?? 'gatunków';
        },

        severityLabel(severity) {
            if (severity === 'conflict' || severity === 'warning') {
                return 'Uwaga';
            }

            return 'Informacja';
        },

        itemMetaText(area, rec) {
            if (area === 'fauna') {
                return [rec.kind, this.zoneLabel(rec.zone)].filter(Boolean).join(' · ');
            }
            if (area === 'flora') {
                return [rec.plantZone, rec.difficulty].filter(Boolean).join(' · ');
            }
            if (area === 'equipment') {
                return [rec.category, rec.brand || rec.producer].filter(Boolean).join(' · ');
            }

            if (area === 'decorations') return rec.kind;

            return [rec.domain, rec.brand || rec.producer].filter(Boolean).join(' · ');
        },

        cardPhoto(item, failedUrls) {
            if (item.thumb && !item.thumbIsTest && !failedUrls.includes(item.thumb)) {
                return { url: item.thumb, isTest: false, shopName: item.thumbShopName ?? null };
            }
            const alpha = this.bundle?.assets?.[item.id]?.alpha;
            if (alpha?.url.split('?')[0].endsWith('.webp') && !failedUrls.includes(alpha.url)) {
                return alpha;
            }
            if (item.area !== 'flora' && item.thumb && item.thumbIsTest && !failedUrls.includes(item.thumb)) {
                return { url: item.thumb, isTest: true, shopName: item.thumbShopName ?? null };
            }

            return null;
        },

        catalogUrl(area, id) {
            return (this.config.catalogProductUrlTemplate ?? '/katalog/__AREA__/__ID__')
                .replace('__AREA__', encodeURIComponent(area))
                .replace('__ID__', encodeURIComponent(id));
        },

        candidateNote(id) {
            return this.faunaCandidateNotes[id] ?? { hasWarning: false, findings: [], discrepancies: [] };
        },

        resetFaunaFilters() {
            this.faunaFilters = { query: '', zone: null, kind: null, compatOnly: false };
        },

        resetFloraFilters() {
            this.floraFilters = { query: '', plantZone: '', difficulty: '', co2: '' };
        },

        openMobileDialog() {
            if (this.$refs.previewDialog && typeof this.$refs.previewDialog.showModal === 'function') {
                this.$refs.previewDialog.showModal();
            }
        },

        closeMobileDialog() {
            if (this.$refs.previewDialog && typeof this.$refs.previewDialog.close === 'function') {
                this.$refs.previewDialog.close();
            }
        },

        get canViewOffers() {
            return this.config.isAuthenticated
                ? Boolean(this.config.canOffers)
                : Boolean(this.config.guestOffersAllowed);
        },

        get offersCitiesList() {
            const list = Array.isArray(this.config.cities) ? [...this.config.cities] : [];
            for (const city of [this.config.userCity, this.offersCity]) {
                if (city && !list.includes(city)) list.unshift(city);
            }

            return list;
        },

        getCsrfToken() {
            return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
                || this.config.csrfToken
                || '';
        },

        async postJson(url, payload) {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': this.getCsrfToken(),
                },
                body: JSON.stringify(payload),
            });

            let data = null;
            try {
                data = await response.json();
            } catch {
                data = null;
            }

            return { ok: response.ok, status: response.status, data };
        },

        extractErrorMessage(data, fallback) {
            if (data && typeof data === 'object') {
                if (data.errors && typeof data.errors === 'object') {
                    for (const key of Object.keys(data.errors)) {
                        const list = data.errors[key];
                        if (Array.isArray(list) && list.length > 0 && typeof list[0] === 'string') {
                            return list[0];
                        }
                    }
                }
                if (typeof data.message === 'string' && data.message.trim() !== '') {
                    return data.message;
                }
            }

            return fallback;
        },

        async loadCities() {
            if (!this.config.citiesUrl || this.citiesLoading || (Array.isArray(this.config.cities) && this.config.cities.length > 0)) {
                return;
            }
            this.citiesLoading = true;
            this.citiesError = false;
            try {
                const response = await fetch(this.config.citiesUrl, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok) throw new Error();
                const data = await response.json();
                this.config.cities = data.cities;
            } catch {
                this.citiesError = true;
            } finally {
                this.citiesLoading = false;
            }
        },

        maybeAutoFetchOffers() {
            this.loadCities();
            if (!this.bundle || !this.canViewOffers || this.items.length === 0) {
                return;
            }
            if (!this.config.isAuthenticated && String(this.offersCity ?? '').trim() === '') {
                return;
            }
            if (!this.offersLoading && (!this.offersResult || this.offersStale)) {
                this.fetchOffers();
            }
        },

        invalidateOffers() {
            this.offersRequestId = (this.offersRequestId ?? 0) + 1;
            this.offersLoading = false;
            this.offersError = null;
            this.offersStale = this.offersStale || this.offersResult !== null;
        },

        changeOffersCity(city) {
            this.offersCity = city;
            this.invalidateOffers();
            this.persistNow();
            this.maybeAutoFetchOffers();
        },

        async fetchOffers() {
            const requestId = this.offersRequestId = (this.offersRequestId ?? 0) + 1;
            this.offersError = null;
            this.offersResult = null;
            if (!this.canViewOffers || !this.config.offersUrl || this.items.length === 0) {
                this.offersLoading = false;
                return;
            }
            const city = String(this.offersCity ?? '').trim();
            if (!this.config.isAuthenticated && city === '') {
                this.offersLoading = false;
                this.offersError = 'Wybierz miasto, aby zobaczyć oferty sklepów w okolicy.';
                this.offersResult = null;

                return;
            }

            const query = () => ({ city: String(this.offersCity ?? '').trim() || null, items: this.items.map(({ area, id, qty }) => ({ area, id, qty })) });
            const payload = query();
            const current = () => this.offersRequestId === requestId && JSON.stringify(query()) === JSON.stringify(payload);
            this.offersLoading = true;
            try {
                const { ok, data } = await this.postJson(this.config.offersUrl, payload);
                if (!current()) return;

                if (!ok) {
                    this.offersError = this.extractErrorMessage(data, 'Nie udało się pobrać ofert sklepów.');

                    return;
                }

                this.offersResult = data;
                this.offersStale = false;
                if (Array.isArray(data?.missing)) {
                    const nextWatched = { ...this.watchedKeys };
                    for (const missingItem of data.missing) {
                        if (missingItem.watched) {
                            nextWatched[this.watchKey(missingItem.area, missingItem.id)] = true;
                        }
                    }
                    this.watchedKeys = nextWatched;
                }
            } catch {
                if (current()) this.offersError = 'Nie udało się połączyć z serwerem podczas sprawdzania ofert.';
            } finally {
                if (this.offersRequestId === requestId) this.offersLoading = false;
            }
        },

        get offersByProduct() {
            const products = new Map();
            for (const group of this.offersResult?.groups ?? []) {
                for (const line of group.lines) {
                    const key = this.watchKey(line.area, line.id);
                    if (!products.has(key)) products.set(key, { key, name: line.name, offers: [] });
                    products.get(key).offers.push({ ...line, locationId: group.locationId, locationLabel: group.shop + ' — ' + group.location });
                }
            }
            return [...products.values()].map(product => ({
                ...product,
                offers: product.offers.sort((a, b) => Number(b.inStock) - Number(a.inStock) || a.priceGrosze - b.priceGrosze || a.offerId - b.offerId),
            }));
        },

        async addLocationToCart(group) {
            await this.addOffersToCart(group.lines.filter(line => line.selected));
        },

        async addOffersToCart(lines) {
            this.cartError = null;
            this.cartFeedback = null;
            if (lines.length === 0 || this.offersStale || this.offersLoading || this.cartPending || !this.config.cartAddUrl) {
                return;
            }

            this.cartPending = true;
            try {
                const { ok, data } = await this.postJson(this.config.cartAddUrl, {
                    lines: lines.map(line => ({
                        offer_id: line.offerId,
                        wanted: line.wanted,
                        ...(this.config.shopping ? { take_qty: line.takeQty } : {}),
                    })),
                });
                if (!ok) {
                    this.cartError = this.extractErrorMessage(data, 'Nie udało się dodać pozycji do koszyka.');

                    return;
                }
                this.cartFeedback = data;
            } catch {
                this.cartError = 'Nie udało się połączyć z serwerem podczas dodawania do koszyka.';
            } finally {
                this.cartPending = false;
            }
        },

        watchKey(area, id) {
            return `${area}:${id}`;
        },

        isWatched(area, id) {
            return Boolean(this.watchedKeys[this.watchKey(area, id)]);
        },

        isWatchPending(area, id) {
            return Boolean(this.watchPendingKeys[this.watchKey(area, id)]);
        },

        watchErrorFor(area, id) {
            return this.watchErrors[this.watchKey(area, id)] ?? null;
        },

        async watchMissingItem(item) {
            const key = this.watchKey(item.area, item.id);
            if (this.watchPendingKeys[key] || !this.config.watchUrl) {
                return;
            }

            this.watchErrors = { ...this.watchErrors, [key]: null };
            this.watchPendingKeys = { ...this.watchPendingKeys, [key]: true };

            try {
                const { ok, data } = await this.postJson(this.config.watchUrl, {
                    area: item.area,
                    id: item.id,
                });
                if (!ok) {
                    this.watchErrors = {
                        ...this.watchErrors,
                        [key]: this.extractErrorMessage(data, 'Nie udało się zapisać obserwacji.'),
                    };

                    return;
                }
                this.watchedKeys = { ...this.watchedKeys, [key]: true };
            } catch {
                this.watchErrors = {
                    ...this.watchErrors,
                    [key]: 'Nie udało się połączyć z serwerem podczas zapisu obserwacji.',
                };
            } finally {
                this.watchPendingKeys = { ...this.watchPendingKeys, [key]: false };
            }
        },

        async savePlan(replacePlanId = this.openedPlanId, replaceRevision = this.planRevision) {
            this.saveError = null;
            this.saveCode = null;
            this.actionPromptNote = null;

            if (!this.config.savePlanUrl || this.planReadOnly || this.planSaving) {
                return;
            }
            const trimmedName = this.planName.trim();
            if (trimmedName === '') {
                this.saveError = 'Podaj nazwę planu przed zapisem.';
                this.$nextTick(() => {
                    document.getElementById('creator-step6-plan-name')?.focus();
                });

                return;
            }

            if (this.tank.mode !== 'band' && !this.volumeResult.valid) {
                this.saveError = 'Uzupełnij poprawne wymiary lub litraż zbiornika w Kroku 1.';

                return;
            }

            const liters = this.tank.mode === 'band' ? null : this.volumeResult.savedLiters;
            const sizeBand = this.tank.mode === 'band'
                ? this.tank.sizeBand
                : (this.volumeResult.sizeBand ?? this.tank.sizeBand);

            this.syncScene();
            const draftPlanId = this.openedPlanId;
            const sentDraft = this.draftSnapshot();
            this.persistDraft(sentDraft);
            if (this.draftStorageConflict) return;

            this.planSaving = true;
            try {
                const { ok, data } = await this.postJson(this.config.savePlanUrl, {
                    name: trimmedName,
                    type: this.tank.type,
                    size_band: sizeBand,
                    liters,
                    temp_band: this.tank.tempBand || null,
                    ph_band: this.tank.phBand || null,
                    replace_plan_id: replacePlanId,
                    replace_plan_revision: replaceRevision,
                    ...(this.extendedStage ? { scene_layout: this.sceneLayout } : {}),
                    items: this.items.map((item) => ({
                        area: item.area,
                        id: item.id,
                        qty: item.qty,
                    })),
                });

                if (!ok) {
                    this.saveError = this.extractErrorMessage(data, 'Nie udało się zapisać planu.');
                    this.saveCode = data?.code ?? null;
                    if (Array.isArray(data?.existingDraftPlans)) {
                        this.draftPlans = data.existingDraftPlans;
                    }

                    return;
                }

                const currentDraft = this.draftSnapshot();
                const keepDraft = currentDraft !== sentDraft || (this.sceneLayout !== null && data.sceneLayoutSaved !== true);
                const previousSnapshot = this.storedDraftSnapshot;
                this.draftChangedInStorage();
                this.openedPlanId = data.planId;
                this.planRevision = data.planRevision;
                const moved = draftPlanId !== this.openedPlanId;
                if (moved) {
                    if (this.incomingSet) this.dismissSharedSet(false);
                    this.storedDraftSnapshot = null;
                }
                const stored = keepDraft && this.persistDraft(this.draftSnapshot());
                if (!this.draftStorageConflict && (!keepDraft || (stored && moved))) {
                    removeStoredDraft(draftPlanId, previousSnapshot);
                    if (!moved) this.storedDraftSnapshot = null;
                }
                window.clearTimeout(this.saveTimer);
                this.saveTimer = null;
                window.history.replaceState({}, '', data.creatorUrl);
                this.draftConflict = false;
                this.savedPlan = data;
                this.convertedTank = null;
                this.convertError = null;

                const entry = { id: data.planId, name: data.planName ?? trimmedName, revision: data.planRevision };
                const idx = this.draftPlans.findIndex((p) => p.id === entry.id);
                if (idx !== -1) {
                    this.draftPlans.splice(idx, 1, entry);
                } else {
                    this.draftPlans.push(entry);
                }
            } catch {
                this.saveError = 'Nie udało się połączyć z serwerem podczas zapisu planu.';
            } finally {
                this.planSaving = false;
            }
        },

        async convertSavedPlan() {
            if (!this.savedPlan?.convertUrl || this.converting) {
                return;
            }

            this.convertError = null;
            this.converting = true;

            try {
                const { ok, data } = await this.postJson(this.savedPlan.convertUrl, {});
                if (!ok) {
                    this.convertError = this.extractErrorMessage(data, 'Nie udało się utworzyć zbiornika z planu.');

                    return;
                }
                this.convertedTank = data;
                this.draftPlans = this.draftPlans.filter((p) => p.id !== this.savedPlan.planId);
            } catch {
                this.convertError = 'Nie udało się połączyć z serwerem podczas tworzenia zbiornika.';
            } finally {
                this.converting = false;
            }
        },
    };
}

export function registerCreatorComponent() {
    if (!window.Alpine || window.__aquariumCreatorRegistered) {
        return;
    }
    window.__aquariumCreatorRegistered = true;
    window.Alpine.data('aquariumCreator', aquariumCreator);
    window.Alpine.data('creatorStage', (loadStage = () => import('./creator/stage3d/index.js')) => {
        let stage;
        let removed = false;
        let focusBeforeAdmire;
        let libraryOpener;
        let tabBeforeLibrary;

        return {
            ready: false,
            failed: false,
            failureReason: '',
            startingStage: false,
            exportingPng: false,
            pngStatus: '',
            view: 'front',
            paused: false,
            selectedId: '',
            anchorStatus: '',
            assetStates: {},
            category: 'decorations',
            categories: { decorations: 'Dekoracje', flora: 'Rośliny', fauna: 'Ryby', ground: 'Dno', backdrop: 'Tło' },
            groundLabels,
            sceneTab: 'add',
            libraryOpen: false,
            admire: false,
            libraryQuery: '',
            openLibrary(category, button) {
                libraryOpener = button;
                tabBeforeLibrary = this.sceneTab;
                if (this.category !== category) this.libraryQuery = '';
                this.category = category;
                this.libraryOpen = true;
                this.sceneTab = 'add';
                this.$nextTick(() => this.$refs.closeLibrary?.focus());
            },
            closeLibrary() {
                this.libraryOpen = false;
                this.sceneTab = tabBeforeLibrary;
                this.$nextTick(() => libraryOpener?.focus());
            },
            openSceneTab(tab, button) {
                if (tab === 'add') {
                    this.openLibrary(this.category, button);
                    return;
                }
                this.sceneTab = tab;
                if (tab === 'shopping' || tab === 'save') {
                    this.goToStep(6, tab === 'save' ? 'creator-step6-plan-name' : undefined);
                }
            },
            get libraryItems() {
                const query = foldText(this.libraryQuery);
                const area = this.category === 'ground' ? 'decorations' : this.category;
                return (this.bundle?.[area] ?? []).filter(item =>
                    (area !== 'decorations' || (item.kind === 'Podłoża') === (this.category === 'ground'))
                    && (area !== 'fauna' || item.kind === 'Ryba')
                    && (!query || foldText(item.name + ' ' + (item.latin ?? '')).includes(query))
                ).map(item => ({ ...item, area }));
            },
            setFinish(field, value) {
                if (!this.scene) return;
                if (JSON.stringify(this.scene[field]) === JSON.stringify(value)) return;
                this.rememberEdit();
                Object.assign(this.scene, { version: SCENE_VERSION, backdrop: this.backdrop, ground: this.scene.ground ?? 'sand', [field]: value });
                this.persistNow();
            },
            selectBackdrop(kind, sides = this.backdrop.sides) {
                this.setFinish('backdrop', { kind, sides: kind !== 'clear' && sides });
            },
            placeFromLibrary(area, id, x, z) {
                const previous = new Set(this.scene?.objects.map(object => object.instanceId));
                const placement = { x, z, previous };
                this.setQty(area, id, this.qtyOf(area, id) + 1, x == null ? null : placement);
                const placed = this.scene?.objects.find(object => !previous.has(object.instanceId) && object.area === area && object.catalogId === id);
                if (placed) {
                    this.selectedId = placed.instanceId;
                    stage?.settle(placed.instanceId, placed);
                }
            },
            startAdmire(button) {
                this.admire = true;
                this.$nextTick(() => this.$refs.admireReturn?.focus());
                focusBeforeAdmire = button;
            },
            stopAdmire() {
                if (!this.admire) return;
                this.admire = false;
                this.$nextTick(() => focusBeforeAdmire?.focus());
            },
            recordPlantHeight(record) {
                const raw = record?.plantSize?.trim() ?? '';
                const size = /\(([^()]*)\)$/.exec(raw)?.[1] ?? raw;
                const match = /^([<>])?\s*(\d+(?:[,.]\d+)?)(?:\s*[-–]\s*\d+(?:[,.]\d+)?)?\s*cm$/i.exec(size);
                return match ? toNullableNumber(match[2]) : null;
            },
            previewHeight(subject) {
                if (this.scene?.period === 'today') return null;
                return this.simulationResults[subject]?.growth?.[this.simulationEnds[subject] ?? 'min'] ?? null;
            },
            growthPreviewNote(row) {
                if (this.scene?.period === 'today') return 'Wysokość wyjściowa.';
                if (row.value === null) return 'Wysokość wyjściowa bez zmian.';
                if (!dimensions(this.tank).measured) return 'Skala rośliny — brak danych. Wysokość wyjściowa bez zmian.';
                const anchors = this.scene.objects.filter(object => object.area + ':' + object.catalogId === row.subject);
                if (!anchors.length) return 'Roślina nie jest rozmieszczona w kadrze.';
                if (!this.ready || anchors.every(object => ['failed', 'missing'].includes(this.assetStates[object.instanceId]))) return 'Podgląd wysokości w kadrze jest niedostępny.';
                return anchors.some(object => this.assetStates[object.instanceId] === 'ready') ? '' : 'Wczytywanie zasobu sceny.';
            },
            fishZone(id) {
                return swimmingZone(this.fishZoneResult(id));
            },
            fishBehavior(id) {
                const schooling = this.simulationResults['fauna:' + id]?.schooling;
                return 'Strefa pływania — ' + simulationValue(this.fishZoneResult(id)) + ' · Stadność — ' + simulationValue(schooling);
            },
            get selectedAnchor() {
                return this.scene?.objects.find(object => object.instanceId === this.selectedId) ?? null;
            },
            setPresentation(field, value) {
                this.scene[field] = value;
                this.persistNow();
            },
            setAnchor(field, input) {
                const anchor = this.selectedAnchor;
                if (!anchor || (field === 'rotationDeg' && anchor.area === 'fauna')) return;
                const value = input.valueAsNumber;
                const next = { ...anchor, [field]: value };
                const valid = insideFloor(next.x, next.z, this.scene.tankGeometry.shape)
                    && Number.isFinite(next.rotationDeg) && next.rotationDeg >= 0 && next.rotationDeg <= 360;
                if (!valid) {
                    input.value = anchor[field];
                    this.anchorStatus = 'Przywrócono poprzednią wartość. Podaj liczbę w podanym zakresie i wybierz miejsce wewnątrz dna.';
                    return;
                }
                this.anchorStatus = '';
                if (anchor[field] !== value) {
                    this.editToday();
                    this.rememberEdit();
                }
                anchor[field] = value;
                this.persistNow();
            },
            removeAnchor() {
                const object = this.selectedAnchor;
                if (!object) return;
                this.editToday();
                this.rememberEdit();
                this.scene.objects = this.scene.objects.filter(entry => entry.instanceId !== object.instanceId);
                delete this.assetStates[object.instanceId];
                const item = this.items.find(entry => entry.area === object.area && entry.id === object.catalogId);
                if (item && --item.qty === 0) this.items = this.items.filter(entry => entry !== item);
                if (item) this.invalidateOffers();
                this.selectedId = '';
                this.sceneTab = 'scene';
                this.recompute();
                this.persistNow();
                this.$nextTick(() => (this.$refs.sceneList?.querySelector('li[data-stage-card] > button') ?? this.$refs.addFirst)?.focus());
            },
            anchorLabel(object, index) {
                return (this.sceneRecord(object)?.name ?? object.catalogId) + ' · ' + (index + 1);
            },
            sceneRecord(object) {
                return this.recordsByKey[object.area + ':' + object.catalogId];
            },
            async init() {
                await this.startStage();
            },
            async startStage() {
                if (this.startingStage || this.ready) return;
                this.startingStage = true;
                try {
                    const { mount } = await loadStage();
                    if (removed) return;
                    stage = mount(this.$refs.viewport, this.$refs.sceneList, reason => {
                        this.ready = false;
                        this.failed = true;
                        this.failureReason = reason;
                        if (this.admire) {
                            this.admire = false;
                            this.sceneTab = 'scene';
                            this.$nextTick(() => this.$refs.sceneListHeading?.focus());
                        }
                    }, (id, status) => { if (status === null) delete this.assetStates[id]; else this.assetStates = { ...this.assetStates, [id]: status }; }, (id, x, z, start) => {
                        this.selectedId = id;
                        const anchor = this.selectedAnchor;
                        if (!anchor || x == null) return;
                        this.editToday();
                        if (start) this.rememberEdit();
                        anchor.x = x;
                        anchor.z = z;
                        stage?.settle(id, anchor);
                        this.persistNow();
                    }, undefined, (area, id, x, z) => this.placeFromLibrary(area, id, x, z));
                    this.assetStates = {};
                    this.failed = false;
                    this.ready = true;
                } catch {
                    this.failed = true;
                    this.failureReason = 'Przeglądarka lub urządzenie nie obsługuje podglądu WebGL 2.';
                } finally {
                    this.startingStage = false;
                }
            },
            async downloadPng() {
                if (this.exportingPng) return;
                this.exportingPng = true;
                this.pngStatus = 'Przygotowywanie kadru…';
                try {
                    if (!this.ready) {
                        await this.startStage();
                        await this.$nextTick();
                    }
                    if (!this.ready) throw new Error('Scena 3D jest niedostępna.');
                    const period = this.futurePreview ? periodLabels[this.scene.period] : periodLabels.today;
                    const missing = this.futurePreview ? this.simulationStatus : '';
                    const withoutAnchors = this.scene && this.cards.length ? 'Część składu znajduje się na liście, poza kadrem.' : '';
                    const caption = [`Okres · ${period}`, `Skala · ${this.dimensionLabel}`, missing, withoutAnchors].filter(Boolean);
                    const blob = await stage.png(caption, this.sand);
                    const url = URL.createObjectURL(blob);
                    const link = document.createElement('a');
                    link.href = url;
                    link.download = 'akwarium.png';
                    link.click();
                    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
                    this.pngStatus = 'Kadr PNG jest gotowy.';
                } catch (error) {
                    this.pngStatus = error?.code === 'png-caption-overflow' ? error.message
                        : 'Nie udało się pobrać kadru PNG. Sprawdź dostępność zasobów i podglądu 3D, a potem ponów próbę.';
                } finally {
                    this.exportingPng = false;
                }
            },
            refresh() {
                if (this.ready) {
                    if (this.extendedStage && !this.scene && this.loading) return;
                    const legacyCards = this.scene ? [] : this.cards;
                    const anchors = this.scene?.objects ?? legacyCards.map((item, index) => {
                        const { x, z } = cardPosition(index, legacyCards.length, item.area, null, 0);
                        return { instanceId: item.area + ':' + item.id, area: item.area, catalogId: item.id, x: x + 0.5, z: 0.5 - z, rotationDeg: 0 };
                    });
                    const objects = anchors.map(object => {
                        const record = this.sceneRecord(object);
                        return {
                            ...object, kind: record?.kind, name: record?.name ?? object.catalogId,
                            heightCm: object.area === 'flora' ? this.previewHeight('flora:' + object.catalogId) ?? this.recordPlantHeight(record) : null,
                            lengthCm: object.area === 'fauna'
                                ? (this.bundle?.assets?.[object.catalogId]?.glb?.scaleCm ?? this.bundle?.assets?.[object.catalogId]?.alpha?.scaleCm ?? null)
                                : null,
                            zone: object.area === 'fauna' ? this.fishZone(object.catalogId) : null,
                            schooling: this.simulationResults['fauna:' + object.catalogId]?.schooling,
                        };
                    });
                    stage.update(this.tank, this.scene?.camera ?? this.view, this.paused, this.scene?.ground === 'gravel' ? null : this.sand?.url, this.scene?.light ?? 'auto', objects, this.bundle?.assets ?? {}, {
                        backdrop: this.backdrop, ground: this.scene?.ground, period: this.futurePreview ? this.scene.period : 'today',
                        periodWithData: this.simulationRows.some(row => row.value !== null && ['growth', 'maturation', 'population'].includes(row.feature)),
                        admire: this.admire,
                        opening: !(this.selectedAnchor || this.sceneTab === 'scene' || (this.sceneTab === 'add' && this.libraryOpen)),
                        fishTriangleLimit: this.config.fishTriangleLimit,
                    });
                }
            },
            get dimensionLabel() {
                const size = dimensions(this.tank);
                if (!size.measured) return 'Wymiary — brak danych. Proporcje poglądowe.';
                if (size.cylinder) return 'Średnica ' + size.width + ' cm · wysokość wody ' + size.height + ' cm';
                return 'Długość ' + size.width + ' cm · szerokość ' + size.depth + ' cm · wysokość wody ' + size.height + ' cm';
            },
            get emptySceneLabel() {
                return this.scene?.ground === 'gravel' ? 'Pusty zbiornik ze żwirem' : 'Pusty zbiornik z piaskiem';
            },
            get sand() {
                const id = this.items.find(item => item.area === 'decorations' && this.bundle?.assets?.[item.id]?.sand)?.id;
                return this.bundle?.assets?.[id]?.sand;
            },
            get cards() {
                const placed = new Map();
                for (const object of this.scene?.objects ?? []) {
                    const key = object.area + ':' + object.catalogId;
                    placed.set(key, (placed.get(key) ?? 0) + 1);
                }
                const areas = this.scene ? ['fauna', 'flora', 'decorations'] : ['fauna', 'flora'];
                return this.items.filter(line => areas.includes(line.area)).map(line => ({
                    ...this.recordsByKey[line.area + ':' + line.id],
                    ...line,
                    qty: line.qty - (placed.get(line.area + ':' + line.id) ?? 0),
                })).filter(item => item.qty > 0);
            },
            sceneAsset(id) {
                const entry = this.bundle?.assets?.[id];
                if (!entry) return undefined;
                if (this.recordsByKey['decorations:' + id]) return entry.alpha;
                return entry.glb ?? entry.alpha;
            },
            sceneAssetKind(id) {
                return !this.recordsByKey['decorations:' + id] && this.bundle?.assets?.[id]?.glb
                    ? 'model ze zdjęcia'
                    : 'wycięto tło';
            },
            scenePhoto(id) {
                const alpha = this.bundle?.assets?.[id]?.alpha;
                return alpha?.url.split('?')[0].endsWith('.webp') ? alpha : null;
            },
            get sceneSources() {
                const anchors = this.scene?.objects ?? this.cards.map(item => ({ area: item.area, catalogId: item.id }));
                const seen = new Map();
                for (const object of anchors) {
                    const entry = this.bundle?.assets?.[object.catalogId];
                    if (!entry) continue;
                    const record = this.sceneRecord(object);
                    const name = record?.name ?? object.catalogId;
                    if (object.area === 'fauna' && record?.kind === 'Ryba') {
                        if (entry.glb) {
                            const key = JSON.stringify(['glb', entry.glb.author, entry.glb.source, entry.glb.licence, name]);
                            if (!seen.has(key)) seen.set(key, { key, name, ...entry.glb, kind: 'model ze zdjęcia' });
                        } else if (entry.alpha) {
                            const key = JSON.stringify(['alpha', entry.alpha.author, entry.alpha.source, entry.alpha.licence, name]);
                            if (!seen.has(key)) seen.set(key, { key, name, ...entry.alpha, kind: 'wycięto tło' });
                        }
                    } else if (object.area === 'decorations' && entry.glb) {
                        const key = JSON.stringify(['decor', entry.glb.author, entry.glb.source, entry.glb.licence, name]);
                        if (!seen.has(key)) seen.set(key, { key, name, ...entry.glb, kind: null });
                    }
                }
                if (this.sand) {
                    const key = JSON.stringify(['sand', this.sand.author, this.sand.source, this.sand.licence]);
                    if (!seen.has(key)) seen.set(key, { key, name: 'Podłoże', ...this.sand, kind: null });
                }
                return [...seen.values()];
            },
            destroy() {
                removed = true;
                stage?.dispose();
            },
        };
    });
}

if (typeof window !== 'undefined') {
    window.__creatorModuleLoaded = true;
    if (window.Alpine) registerCreatorComponent();
    document.addEventListener('alpine:init', registerCreatorComponent);
}
