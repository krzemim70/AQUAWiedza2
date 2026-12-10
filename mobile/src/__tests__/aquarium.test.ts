import type { TankDetail, TankSummary } from '@/lib/api';
import {
  formatDateInputLocal,
  formatMethodLabelOrNull,
  formatNumberPl,
  mapMethodLabel,
  mapSizeBandLabel,
  mapTankDetailView,
  mapTankSummaryView,
  parseDateInputLocal,
  parsePolishDecimal,
  parseVolumeLiters,
} from '@/lib/aquarium';

describe('parsowanie liczb i dat pomiarów', () => {
  it('parsuje liczby z przecinkiem i kropką', () => {
    expect(parsePolishDecimal('7,2', { decimals: 2, max: 99.99 })).toEqual({
      ok: true,
      value: 7.2,
    });
    expect(parsePolishDecimal('7.25', { decimals: 2, max: 99.99 })).toEqual({
      ok: true,
      value: 7.25,
    });
    expect(parsePolishDecimal(' 24,5 ', { decimals: 1, max: 99.9 })).toEqual({
      ok: true,
      value: 24.5,
    });
    expect(parsePolishDecimal('0,025', { decimals: 3, max: 999.999 })).toEqual({
      ok: true,
      value: 0.025,
    });
    expect(parsePolishDecimal('   ', { decimals: 2 })).toEqual({
      ok: true,
      value: null,
    });
  });

  it('odrzuca niepoprawne wartości liczbowe, ujemne i przekraczające dokładność', () => {
    expect(parsePolishDecimal('abc', { decimals: 2 }).ok).toBe(false);
    expect(parsePolishDecimal('-1,5', { decimals: 2 }).ok).toBe(false);
    expect(parsePolishDecimal('7,123', { decimals: 2 }).ok).toBe(false);
    expect(parsePolishDecimal('120', { decimals: 1, max: 99.9 }).ok).toBe(false);
    expect(parsePolishDecimal('7,2,1', { decimals: 2 }).ok).toBe(false);
  });

  it('parsuje litraż zbiornika jako dodatnią liczbę całkowitą', () => {
    expect(parseVolumeLiters('120')).toEqual({ ok: true, value: 120 });
    expect(parseVolumeLiters(' 60 ')).toEqual({ ok: true, value: 60 });
    expect(parseVolumeLiters('').ok).toBe(false);
    expect(parseVolumeLiters('0').ok).toBe(false);
    expect(parseVolumeLiters('12,5').ok).toBe(false);
    expect(parseVolumeLiters('sto').ok).toBe(false);
  });

  it('formatuje liczby po polsku i obsługuje brak danych', () => {
    expect(formatNumberPl(7.25, 2)).toBe('7,25');
    expect(formatNumberPl(24.5, 1)).toBe('24,5');
    expect(formatNumberPl(null)).toBe('brak danych');
    expect(formatNumberPl(undefined)).toBe('brak danych');
  });

  it('parsuje i formatuje datę pomiaru w formacie lokalnym', () => {
    const sampleDate = new Date(2026, 11, 9, 14, 35, 0);
    expect(formatDateInputLocal(sampleDate)).toBe('2026-12-09 14:35');
    expect(parseDateInputLocal('2026-12-09 14:35')).not.toBeNull();
    expect(parseDateInputLocal('2026-12-09T10:30:00Z')).toBe('2026-12-09T10:30:00.000Z');
    expect(parseDateInputLocal('2026-02-31 10:00')).toBeNull();
    expect(parseDateInputLocal('niepoprawna')).toBeNull();
  });
});

describe('mapowanie odpowiedzi zbiornika', () => {
  it('mapuje podsumowanie zbiornika z ostatnim pomiarem', () => {
    const apiTank: TankSummary = {
      id: 14,
      name: 'Salon',
      type: 'Ogólne / Towarzyskie',
      volume_liters: 120,
      size_band: 'medium',
      size_band_label: 'Średnie (101L - 250L)',
      latest_measurement: {
        id: 55,
        measured_at: '2026-12-09T09:30:00Z',
        method: 'drop',
        values: {
          ph: 7.2,
          temp_c: 24.5,
          kh: null,
          gh: null,
          no3: 15,
          po4: null,
          no2: null,
          nh4: null,
          ec_us_cm: null,
        },
      },
    };

    const view = mapTankSummaryView(apiTank);

    expect(view.id).toBe(14);
    expect(view.name).toBe('Salon');
    expect(view.typeLabel).toBe('Ogólne / Towarzyskie');
    expect(view.volumeLabel).toBe('120 l');
    expect(view.sizeBandLabel).toBe('Średnie (101L - 250L)');
    expect(view.hasLatestMeasurement).toBe(true);
    expect(view.latestMethod).toBe('Test kropelkowy');
    expect(view.latestMethodLabel).toBe('Test kropelkowy');
    expect(view.latestReadings).toEqual([
      { key: 'ph', label: 'pH', shortLabel: 'pH', value: 7.2, formattedValue: '7,2' },
      {
        key: 'temp_c',
        label: 'Temperatura (°C)',
        shortLabel: 'Temp.',
        value: 24.5,
        formattedValue: '24,5 °C',
      },
      {
        key: 'no3',
        label: 'NO3 (mg/l)',
        shortLabel: 'NO3',
        value: 15,
        formattedValue: '15 mg/l',
      },
    ]);
  });

  it('mapuje brakujące pola zbiornika i obsady na „brak danych”', () => {
    const apiDetail: TankDetail = {
      id: 21,
      name: 'Krewetkarium',
      type: 'Nano / Krewetkarium',
      volume_liters: null,
      size_band: 'nano',
      size_band_label: null,
      latest_measurement: null,
      fish_size_band: null,
      temp_band: null,
      ph_band: null,
      notes: '  ',
      created_at: '2026-12-09T10:00:00Z',
      updated_at: '2026-12-09T10:00:00Z',
      livestock: [
        {
          id: 1,
          area: 'fauna',
          catalog_id: 'FN0029',
          name: 'Neon Innesa',
          quantity: 10,
        },
        {
          id: 2,
          area: 'flora',
          catalog_id: 'FL0001',
          name: null,
          quantity: 3,
        },
      ],
      equipment: [
        {
          id: 9,
          area: 'equipment',
          catalog_id: 'EQ0001',
          name: null,
          quantity: 1,
          installed_on: null,
        },
      ],
    };

    const view = mapTankDetailView(apiDetail);

    expect(view.volumeLabel).toBe('brak danych');
    expect(view.sizeBandLabel).toBe('Nano (< 40 l)');
    expect(view.hasLatestMeasurement).toBe(false);
    expect(view.latestMeasurementDate).toBe('brak danych');
    expect(view.latestMethod).toBeNull();
    expect(view.latestMethodLabel).toBe('brak danych');
    expect(view.notes).toBeNull();
    expect(view.livestock).toEqual([
      { id: 1, areaLabel: 'Fauna', catalogId: 'FN0029', name: 'Neon Innesa', quantity: 10 },
      { id: 2, areaLabel: 'Roślina', catalogId: 'FL0001', name: 'brak danych', quantity: 3 },
    ]);
    expect(view.equipment).toEqual([
      { id: 9, catalogId: 'EQ0001', name: 'brak danych', quantity: 1, installedOn: null },
    ]);

    expect(mapSizeBandLabel(null, null)).toBe('brak danych');
    expect(mapMethodLabel(null)).toBe('brak danych');
    expect(mapMethodLabel('meter')).toBe('Miernik');
    expect(formatMethodLabelOrNull(null)).toBeNull();
    expect(formatMethodLabelOrNull('   ')).toBeNull();
    expect(formatMethodLabelOrNull('drop')).toBe('Test kropelkowy');
  });
});
