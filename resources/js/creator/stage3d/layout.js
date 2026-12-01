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
