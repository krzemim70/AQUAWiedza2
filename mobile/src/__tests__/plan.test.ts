import { displayOrMissing, formatDateTimePl, mapPlanLabel } from '@/lib/plan';
import { isVersionLower } from '@/lib/version';

describe('mapowanie planu i formatowanie danych', () => {
  it('mapuje wartości techniczne planu na Free i Pro', () => {
    expect(mapPlanLabel('tank')).toBe('Free');
    expect(mapPlanLabel('TANK')).toBe('Free');
    expect(mapPlanLabel('fishroom')).toBe('Pro');
    expect(mapPlanLabel('Fishroom')).toBe('Pro');
    expect(mapPlanLabel(null, 'Free')).toBe('Free');
    expect(mapPlanLabel(null, 'Pro')).toBe('Pro');
  });

  it('zwraca „brak danych” dla nieznanych i pustych wartości planu', () => {
    expect(mapPlanLabel('drop')).toBe('brak danych');
    expect(mapPlanLabel('unknown')).toBe('brak danych');
    expect(mapPlanLabel('')).toBe('brak danych');
    expect(mapPlanLabel(null)).toBe('brak danych');
    expect(mapPlanLabel(undefined, null)).toBe('brak danych');
    expect(mapPlanLabel('drop', 'Gość')).toBe('brak danych');
  });

  it('zwraca „brak danych” dla pustych wartości tekstowych i niepoprawnych dat', () => {
    expect(displayOrMissing('Anna')).toBe('Anna');
    expect(displayOrMissing('   ')).toBe('brak danych');
    expect(displayOrMissing(null)).toBe('brak danych');
    expect(formatDateTimePl(null)).toBe('brak danych');
    expect(formatDateTimePl('nieprawidlowa-data')).toBe('brak danych');
    expect(formatDateTimePl('2026-12-01T10:05:00Z')).toMatch(/^\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}$/);
  });

  it('poprawnie porównuje wersję aplikacji z min_app_version', () => {
    expect(isVersionLower('1.0.0', '1.0.0')).toBe(false);
    expect(isVersionLower('1.0.0', '1.0.1')).toBe(true);
    expect(isVersionLower('1.2.0', '1.10.0')).toBe(true);
    expect(isVersionLower('1.10.0', '1.2.0')).toBe(false);
    expect(isVersionLower('2.0.0', '1.9.9')).toBe(false);
    expect(isVersionLower('0.9.5', '1.0.0')).toBe(true);
  });
});
