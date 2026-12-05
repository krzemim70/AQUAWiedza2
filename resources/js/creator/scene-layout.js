export const SCENE_VERSION = 2;

export const backdropLabels = { clear: 'Przezroczyste', black: 'Czarne', navy: 'Granatowe', frosted: 'Mleczne' };
export const groundLabels = { sand: 'Jasny piasek', gravel: 'Drobny żwir' };

const cameras = ['front', 'perspective', 'top'];
const lights = ['auto', 'day', 'night'];
const periods = ['today', 'threeMonths', 'year'];
const key = (area, id) => JSON.stringify([area, id]);

export function unsupportedScene(layout) {
    return layout != null && ![1, SCENE_VERSION].includes(layout.version);
}

export function insideFloor(x, z, shape) {
    return Number.isFinite(x) && Number.isFinite(z) && x >= 0 && x <= 1 && z >= 0 && z <= 1
        && (shape !== 'cylinder' || (x - 0.5) ** 2 + (z - 0.5) ** 2 <= 0.25);
}

export function sceneGeometry(tank) {
    const { mode } = tank;
    if (mode === 'band') return { mode, shape: 'cuboid' };
    if (mode === 'liters') return { mode, shape: 'cuboid', liters: tank.liters, deduct: tank.deduct };
    const { shape, height, deduct } = tank;
    return shape === 'cylinder'
        ? { mode, shape, diameter: tank.diameter, height, deduct }
        : { mode, shape, length: tank.length, width: tank.width, height, deduct };
}

export function sceneTank(layout) {
    if (!layout || unsupportedScene(layout)) return {};
    const geometry = layout.tankGeometry;
    if (!geometry || !['band', 'liters', 'dimensions'].includes(geometry.mode)
        || !['cuboid', 'cylinder'].includes(geometry.shape)) return {};

    return sceneGeometry(geometry);
}

export function reconcileScene(layout, tankGeometry, items, autoAnchorLimit, canAnchor) {
    if (unsupportedScene(layout)) return layout;
    const quantities = new Map(items.map(item => [key(item.area, item.id), item.qty]));
    const ids = new Set();
    const objects = [];
    for (const object of Array.isArray(layout?.objects) ? layout.objects : []) {
        if (!object || typeof object.area !== 'string' || typeof object.catalogId !== 'string'
            || typeof object.instanceId !== 'string' || !object.instanceId.trim() || object.instanceId.length > 64
            || ids.has(object.instanceId) || !insideFloor(object.x, object.z, 'cuboid')
            || !Number.isFinite(object.rotationDeg) || object.rotationDeg < 0 || object.rotationDeg > 360) continue;

        const line = key(object.area, object.catalogId);
        const remaining = quantities.get(line);
        if (!(remaining > 0)) continue;
        quantities.set(line, remaining - 1);
        ids.add(object.instanceId);

        let { x, z } = object;
        if (!insideFloor(x, z, tankGeometry.shape)) {
            const scale = 0.499 / Math.hypot(x - 0.5, z - 0.5);
            x = 0.5 + (x - 0.5) * scale;
            z = 0.5 + (z - 0.5) * scale;
        }
        objects.push({ instanceId: object.instanceId, area: object.area, catalogId: object.catalogId, x, z, rotationDeg: object.rotationDeg });
    }

    let serial = 0;
    const eligible = items.filter(canAnchor);
    // Najpierw po jednej kotwicy na pozycję, dopiero potem kolejne sztuki.
    while (objects.length < autoAnchorLimit && eligible.length > 0) {
        for (let i = eligible.length - 1; i >= 0 && objects.length < autoAnchorLimit; i--) {
            const { area, id } = eligible[i];
            const line = key(area, id);
            const remaining = quantities.get(line);
            if (!(remaining > 0)) {
                eligible.splice(i, 1);
                continue;
            }
            let instanceId;
            do {
                instanceId = 'anchor-' + ++serial;
            } while (ids.has(instanceId));
            const x = 0.18 + (serial * 0.61803398875 % 1) * 0.64;
            const z = 0.18 + (serial * 0.41421356237 % 1) * 0.64;
            objects.push({ instanceId, area, catalogId: id, x, z, rotationDeg: 0 });
            quantities.set(line, remaining - 1);
        }
    }

    return {
        version: layout?.version ?? SCENE_VERSION,
        ...(layout?.version === 1 ? {} : {
            backdrop: {
                kind: Object.hasOwn(backdropLabels, layout?.backdrop?.kind) ? layout.backdrop.kind : layout ? 'clear' : 'black',
                sides: layout?.backdrop?.sides === true && layout.backdrop.kind !== 'clear',
            },
            ground: Object.hasOwn(groundLabels, layout?.ground) ? layout.ground : 'sand',
        }),
        tankGeometry,
        camera: cameras.includes(layout?.camera) ? layout.camera : 'front',
        light: lights.includes(layout?.light) ? layout.light : 'auto',
        period: periods.includes(layout?.period) ? layout.period : 'today',
        objects,
    };
}
