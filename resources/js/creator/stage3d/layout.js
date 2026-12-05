export const CYLINDER_FRONT_ARC = 0.64;

export function dimensions(tank) {
    const cylinder = tank.mode === 'dimensions' && tank.shape === 'cylinder';
    const values = (cylinder
        ? [tank.diameter, tank.height, tank.diameter]
        : [tank.length, tank.height, tank.width]
    ).map(value => Number(String(value ?? '').replace(',', '.')));
    const measured = tank.mode === 'dimensions' && values.every(value => Number.isFinite(value) && value > 0);
    const [width, height, depth] = measured ? values : (cylinder ? [1, 0.8, 1] : [1, 0.5, 0.48]);

    return { width, height, depth, cylinder, measured };
}

export function cardPosition(index, count, area, zone, seconds) {
    const swimming = area === 'fish' && [0, 1, 2].includes(zone);
    const baseX = ((index + 0.5) / count - 0.5) * 0.68;
    return {
        x: baseX + (swimming ? Math.sin(seconds * 0.35 + index) * 0.065 : 0),
        y: swimming ? [-0.27, 0, 0.28][zone] : (area === 'flora' ? -0.32 : 0),
        z: ((index % 3) - 1) * 0.12,
    };
}

export function swimmingZone(value) {
    const label = typeof value === 'string' ? value.trim().toLocaleLowerCase('pl') : '';
    if (['dno', 'przy dnie', 'dolna'].includes(label)) return 0;
    if (['środek', 'środkowa'].includes(label)) return 1;
    if (['powierzchnia', 'przy powierzchni', 'górna'].includes(label)) return 2;
    return null;
}

export function anchoredCardPosition(card) {
    const zone = card.area === 'fish' && card.zone !== '' && card.zone != null ? Number(card.zone) : null;
    return {
        x: Number(card.x) - 0.5,
        y: [-0.27, 0, 0.28][zone] ?? ({ flora: -0.32, decorations: -0.43 })[card.area] ?? 0,
        z: 0.5 - Number(card.z),
    };
}

export function plantHeightScale(size, asset, height) {
    return size.measured && Number.isFinite(asset?.scaleCm) && asset.scaleCm > 0 && Number.isFinite(height) && height > 0
        ? height / Math.max(size.width, size.height, size.depth)
        : null;
}
