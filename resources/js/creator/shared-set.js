import { calculateVolume } from './engine.js';
import { backdropLabels, groundLabels, insideFloor, reconcileScene, sceneGeometry, SCENE_VERSION } from './scene-layout.js';

const VERSION = 1;
const areas = ['fauna', 'flora', 'equipment', 'care', 'decorations'];
const tankFields = ['mode', 'shape', 'sizeBand', 'type', 'liters', 'length', 'width', 'height', 'diameter', 'deduct', 'tempBand', 'phBand'];
const cameras = ['front', 'perspective', 'top'];
const lights = ['auto', 'day', 'night'];
const periods = ['today', 'threeMonths', 'year'];
const tuple = (value, length) => Array.isArray(value) && value.length === length;

export function encodeSharedSet({ batchId, tank, items, scene_layout: layout }) {
    const lines = items.map(({ area, id, qty }) => [area, id, qty]);
    const lineIndexes = new Map(items.map(({ area, id }, index) => [area + ':' + id, index]));
    const scene = layout && reconcileScene(layout, sceneGeometry(tank), items, 0, () => false);
    const frame = scene && [
        SCENE_VERSION, scene.camera, scene.light, scene.period, scene.backdrop?.kind ?? 'clear',
        scene.backdrop?.sides ?? false, scene.ground ?? 'sand',
        scene.objects.map((object, index) => ['anchor-' + (index + 1), lineIndexes.get(object.area + ':' + object.catalogId), object.x, object.z, object.rotationDeg]),
    ];
    const body = JSON.stringify([VERSION, batchId, tankFields.map(field => tank[field]), lines, frame]);
    const bytes = new TextEncoder().encode(body);
    return btoa(Array.from(bytes, byte => String.fromCharCode(byte)).join('')).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

export function decodeSharedSet(token, bundle, records, limits) {
    if (typeof token !== 'string' || token.length > limits.length || !/^[\w-]+$/.test(token)) return null;
    let data;
    try {
        const bytes = Uint8Array.from(atob(token.replace(/-/g, '+').replace(/_/g, '/')), char => char.charCodeAt(0));
        data = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(bytes));
    } catch {
        return null;
    }
    if (!tuple(data, 5)) return null;
    const [version, batchId, fields, lines, frame] = data;
    if (version !== VERSION || !Number.isSafeInteger(batchId) || batchId < 1 || batchId !== bundle.batchId
        || !tuple(fields, tankFields.length) || !Array.isArray(lines) || lines.length > limits.items) return null;

    const tank = Object.fromEntries(tankFields.map((field, i) => [field, fields[i]]));
    const { mode, shape, sizeBand, type, tempBand, phBand, deduct } = tank;
    const dicts = bundle.dicts;
    const code = (list, value) => list.some(entry => entry.code === value);
    const tankGeometry = sceneGeometry(tank);
    if (!['band', 'liters', 'dimensions'].includes(mode) || !['cuboid', 'cylinder'].includes(shape)
        || tankGeometry.shape !== shape || fields.slice(4, 10).some((value, i) => value !== (tankGeometry[tankFields[4 + i]] ?? null))
        || !dicts.tankTypes.includes(type) || !code(dicts.tankBands, sizeBand)
        || (tempBand !== null && !code(dicts.tempBands, tempBand))
        || (phBand !== null && !code(dicts.phBands, phBand))
        || fields.slice(4, 10).some(value => value !== null && (!Number.isFinite(value) || value < 0))
        || (deduct !== null && deduct > bundle.rules.limits.volume_l.max)
        || !calculateVolume(tank, bundle.rules).valid) return null;
    for (const field of ['liters', 'length', 'width', 'height', 'diameter']) {
        const range = bundle.rules.limits[field === 'liters' ? 'volume_l' : 'dimension_cm'];
        if (tank[field] !== null && (tank[field] < range.min || tank[field] > range.max)) return null;
    }

    const items = [];
    const seen = new Set();
    for (const line of lines) {
        if (!tuple(line, 3)) return null;
        const [area, id, qty] = line;
        if (!areas.includes(area) || typeof id !== 'string' || !Number.isInteger(qty) || qty < 1 || qty > limits.quantity) return null;
        const key = area + ':' + id;
        if (!Object.hasOwn(records, key) || seen.has(key)) return null;
        seen.add(key);
        items.push({ area, id, qty });
    }
    if (frame === null) return { tank, items, layout: null };
    if (!tuple(frame, 8)) return null;
    const [sceneVersion, camera, light, period, kind, sides, ground, anchors] = frame;
    if (sceneVersion !== SCENE_VERSION || !cameras.includes(camera) || !lights.includes(light) || !periods.includes(period)
        || typeof kind !== 'string' || !Object.hasOwn(backdropLabels, kind) || typeof sides !== 'boolean'
        || (kind === 'clear' && sides) || typeof ground !== 'string' || !Object.hasOwn(groundLabels, ground)
        || !Array.isArray(anchors)) return null;

    const quantities = items.map(item => item.qty);
    const objects = [];
    seen.clear();
    for (const anchor of anchors) {
        if (!tuple(anchor, 5)) return null;
        const [instanceId, line, x, z, rotationDeg] = anchor;
        if (typeof instanceId !== 'string' || !instanceId.trim() || instanceId.length > 64 || seen.has(instanceId)
            || !Number.isInteger(line) || !(quantities[line] > 0) || !insideFloor(x, z, tankGeometry.shape)
            || !Number.isFinite(rotationDeg) || rotationDeg < 0 || rotationDeg > 360) return null;
        const { area, id } = items[line];
        if (!['fauna', 'flora', 'decorations'].includes(area) || records[area + ':' + id].kind === 'Podłoża') return null;
        seen.add(instanceId);
        quantities[line]--;
        objects.push({ instanceId: 'anchor-' + (objects.length + 1), area, catalogId: id, x, z, rotationDeg });
    }
    return { tank, items, layout: { version: sceneVersion, tankGeometry, camera, light, period, backdrop: { kind, sides }, ground, objects } };
}
