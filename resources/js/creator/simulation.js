import { unmatchedSimulationKeys } from './engine.js';

export const periodLabels = { today: 'Dziś', threeMonths: 'Za 3 miesiące', year: 'Za rok' };

const fieldLabels = {
    stage: 'Stadium', size_cm: 'Wysokość (cm)', count: 'Liczebność (szt.)',
    ph: 'pH', temp_c: 'Temperatura (°C)', light_hours: 'Czas oświetlenia (godz.)',
    ammonia_mg_l: 'Amoniak (mg/l)', nitrite_mg_l: 'Azotyny (mg/l)',
    co2: 'Podawanie CO₂', co2_mg_l: 'CO₂ (mg/l)', kh: 'Twardość węglanowa', gh: 'Twardość ogólna',
};

function fieldLabel(key) {
    return Object.hasOwn(fieldLabels, key) ? fieldLabels[key] : key.replaceAll('_', ' ');
}

function conditionGroup(fact, key) {
    return fact.feature === 'maturation' && ['ammonia_mg_l', 'nitrite_mg_l'].includes(key) ? 'observations' : 'conditions';
}

export function simulationFields(facts) {
    const groups = new Map();
    for (const fact of facts) {
        const add = (group, key, constraint) => {
            const type = typeof constraint === 'object' ? 'number' : typeof constraint;
            const id = key + ':' + type;
            if (!groups.has(group)) groups.set(group, new Map());
            groups.get(group).set(id, { id, group, key, type, label: fieldLabel(key) });
        };
        for (const [key, constraint] of Object.entries(fact.initial)) add(fact.subject, key, constraint);
        for (const [key, constraint] of Object.entries(fact.conditions)) add(conditionGroup(fact, key), key, constraint);
    }

    return [...groups].map(([group, fields]) => ({ group, fields: [...fields.values()] }));
}

export function simulationValue(value) {
    if (value == null) return 'brak danych';
    if (typeof value === 'boolean') return value ? 'tak' : 'nie';
    if (typeof value === 'object') return value.min === value.max ? String(value.min) : value.min + '–' + value.max;
    return String(value);
}

export function simulationConstraints(constraints) {
    return Object.entries(constraints).map(([key, value]) => fieldLabel(key) + ' = ' + simulationValue(value)).join(', ');
}

export function simulationReason(row, facts, initial, conditions, observations) {
    if (row.reason === 'initial' || row.reason === 'conditions') {
        const missing = new Set();
        for (const fact of facts) {
            const initialKeys = unmatchedSimulationKeys(initial, fact.initial);
            if (row.reason === 'initial') {
                initialKeys.forEach(key => missing.add(key));
            } else if (initialKeys.length === 0) {
                const actual = { ...conditions };
                for (const key of Object.keys(fact.conditions)) {
                    if (conditionGroup(fact, key) === 'observations') actual[key] = observations[key];
                }
                unmatchedSimulationKeys(actual, fact.conditions).forEach(key => missing.add(key));
            }
        }
        const group = row.reason === 'initial' ? 'Stan początkowy' : 'Warunki lub pomiary';
        const names = [...missing].map(fieldLabel).join(', ');
        return names ? group + ' — brak pasujących danych (' + names + ')' : group + ' — brak pasujących danych';
    }
    return ({ noFact: 'Brak faktu dla tego okresu', conflict: 'Rozbieżne źródła', scale: 'Brak wymiarów sceny' })[row.reason] ?? '';
}
