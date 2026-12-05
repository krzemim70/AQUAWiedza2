import assert from 'node:assert/strict';
import test from 'node:test';
import { decodeSharedSet, encodeSharedSet } from '../../resources/js/creator/shared-set.js';

const limits = { length: 7000, items: 500, quantity: 9999 };
const band = { code: 'medium', volume: 100 };
const rules = { tankBands: [band], limits: { volume_l: { min: 1, max: 1000 }, dimension_cm: { min: 1, max: 200 } } };
const tank = {
    mode: 'dimensions', shape: 'cylinder', sizeBand: 'medium', type: 'Ogólne / Towarzyskie',
    liters: null, length: null, width: null, height: 40, diameter: 60, deduct: null, tempBand: null, phBand: null,
};
const bundle = { batchId: 7, rules, dicts: { tankTypes: [tank.type], tempBands: [], phBands: [], tankBands: [band] } };
const records = { 'fauna:FN0001': { kind: 'Ryba' } };
const draft = {
    batchId: 7, tank, items: [{ area: 'fauna', id: 'FN0001', qty: 6, price: 99 }],
    planName: 'Moja nazwa', offersCity: 'Moje miasto', planRevision: 'rewizja', cart: 'koszyk',
    scene_layout: {
        version: 2, backdrop: { kind: 'navy', sides: true }, ground: 'gravel', camera: 'top', light: 'night', period: 'year',
        objects: [{ instanceId: 'anchor-1', area: 'fauna', catalogId: 'FN0001', x: 0.4, z: 0.7, rotationDeg: 90 }],
    },
};

const token = encodeSharedSet(draft);
const decode = value => decodeSharedSet(value, bundle, records, limits);

test('odtwarza skład, układ i okres bez danych prywatnych', () => {
    const raw = Buffer.from(token, 'base64url').toString('utf8');
    assert.doesNotMatch(raw, /Moja nazwa|Moje miasto|rewizja|koszyk|price/);
    const result = decode(token);
    assert.deepEqual(result.tank, tank);
    assert.deepEqual(result.items, [{ area: 'fauna', id: 'FN0001', qty: 6 }]);
    assert.deepEqual(result.layout.backdrop, draft.scene_layout.backdrop);
    assert.deepEqual(result.layout.objects, draft.scene_layout.objects);
    assert.equal(result.layout.period, 'year');
});

test('odrzuca nadmiarowy, uszkodzony, obcy i niepoprawny zestaw', () => {
    assert.equal(decode('A'.repeat(7001)), null);
    assert.equal(decode('%'), null);
    for (const mutate of [
        data => { data[0] = 2; },
        data => { data[1] = 8; },
        data => { data[2][8] = 0; },
        data => { data[3][0][2] = 0; },
        data => { data[3][0][0] = { toString: null, valueOf: null }; },
        data => { data[3][0][1] = 'FN9999'; },
        data => data[3].push(data[3][0]),
        data => { data[4][4] = 'obce'; },
        data => { data[4][7][0][2] = 1; data[4][7][0][3] = 1; },
        data => data[4][7].push(data[4][7][0]),
        data => data.push('prywatny'),
    ]) {
        const data = JSON.parse(Buffer.from(token, 'base64url'));
        mutate(data);
        assert.equal(decode(Buffer.from(JSON.stringify(data)).toString('base64url')), null);
    }
});

test('nadaje kotwicom neutralne identyfikatory przy zapisie i odtwarzaniu linku', () => {
    const privateDraft = {
        ...draft,
        scene_layout: {
            ...draft.scene_layout,
            objects: [
                { instanceId: 'jan@example.com — Mój prywatny plan', area: 'fauna', catalogId: 'FN0001', x: 0.4, z: 0.7, rotationDeg: 90 },
                { instanceId: 'Tajna notatka', area: 'fauna', catalogId: 'FN0001', x: 0.5, z: 0.5, rotationDeg: 180 },
            ],
        },
    };
    const encoded = encodeSharedSet(privateDraft);
    const raw = Buffer.from(encoded, 'base64url').toString('utf8');
    assert.doesNotMatch(raw, /jan@example\.com|prywatny|Tajna/);

    const restored = decode(encoded);
    assert.deepEqual(restored.layout.objects, [
        { instanceId: 'anchor-1', area: 'fauna', catalogId: 'FN0001', x: 0.4, z: 0.7, rotationDeg: 90 },
        { instanceId: 'anchor-2', area: 'fauna', catalogId: 'FN0001', x: 0.5, z: 0.5, rotationDeg: 180 },
    ]);

    const tampered = JSON.parse(Buffer.from(encoded, 'base64url'));
    tampered[4][7][0][0] = 'klient@example.com';
    tampered[4][7][1][0] = 'Nazwa prywatna';
    const fromTampered = decode(Buffer.from(JSON.stringify(tampered)).toString('base64url'));
    assert.deepEqual(fromTampered.layout.objects.map(object => object.instanceId), ['anchor-1', 'anchor-2']);
});
