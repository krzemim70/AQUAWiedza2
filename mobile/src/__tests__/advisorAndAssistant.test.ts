import { mapAdvisorReportView } from '@/lib/advisor';
import type {
  AdvisorCheckReport,
  AssistantParseData,
  CalculatorResponseData,
} from '@/lib/api';
import { mapAssistantParseView } from '@/lib/assistant';
import { mapCalculatorResultView } from '@/lib/calculators';

describe('mapowanie odpowiedzi Doradcy', () => {
  it('mapuje werdykt, liczniki, ostrzeżenia z dowodem i wiersze kontroli', () => {
    const apiReport: AdvisorCheckReport = {
      assessed: true,
      verdict: 'notes',
      verdict_label: 'Są uwagi zgodności',
      unknown_count: 1,
      counts: {
        conflict: 1,
        warning: 1,
        info: 0,
      },
      findings: [
        {
          key: 'temperature_pair:FN0011:FN0090',
          check: 'temperature_pair',
          severity: 'conflict',
          ids: ['FN0011', 'FN0090'],
          text: 'Neon Innesa i Bojownik Syjamski wymagają różnych pasm temperatury.',
          evidence: [
            {
              column: 'Temperatura',
              value: 'Zimna (18-21,5 °C)',
              record_id: 'FN0011',
              batch: 4,
              source: 'katalog',
              text: 'Temperatura: Zimna (18-21,5 °C)',
            },
          ],
        },
      ],
      rows: [
        { check: 'temperature_pair', checked: 1, no_data: 0 },
        { check: 'ph_pair', checked: 0, no_data: 1 },
      ],
    };

    const view = mapAdvisorReportView(apiReport);

    expect(view.assessed).toBe(true);
    expect(view.verdictLabel).toBe('Są uwagi zgodności');
    expect(view.verdictTone).toBe('danger');
    expect(view.unknownCount).toBe(1);
    expect(view.counts).toEqual({ conflict: 1, warning: 1, info: 0 });
    expect(view.findings).toHaveLength(1);
    expect(view.findings[0]?.severityLabel).toBe('Konflikt');
    expect(view.findings[0]?.checkLabel).toBe('Temperatura (pary gatunków)');
    expect(view.findings[0]?.evidence[0]?.record_id).toBe('FN0011');
    expect(view.rows).toEqual([
      {
        check: 'temperature_pair',
        label: 'Temperatura (pary gatunków)',
        checked: 1,
        noData: 0,
      },
      {
        check: 'ph_pair',
        label: 'pH (pary gatunków)',
        checked: 0,
        noData: 1,
      },
    ]);
  });

  it('zwraca bezpieczne etykiety przy braku oceny i pustych polach', () => {
    const emptyReport: AdvisorCheckReport = {
      assessed: false,
      verdict: '',
      verdict_label: '',
      unknown_count: 0,
      counts: { conflict: 0, warning: 0, info: 0 },
      findings: [],
      rows: [],
    };

    const view = mapAdvisorReportView(emptyReport);
    expect(view.assessed).toBe(false);
    expect(view.verdictLabel).toBe('brak danych');
    expect(view.verdictTone).toBe('info');
    expect(view.findings).toEqual([]);
  });
});

describe('mapowanie odpowiedzi kalkulatorów z API', () => {
  it('mapuje wynik liczbowy, wzór, kroki, uwagi i szczegóły objętości', () => {
    const response: CalculatorResponseData = {
      calculator: 'volume',
      formula_name: 'Objętość prostopadłościanu (długość × szerokość × wysokość ÷ 1000)',
      status: 'ok',
      value: 112,
      unit: 'l',
      steps: ['80 × 35 × 40 cm = 112000 cm³ ÷ 1000 = 112,00 l'],
      notes: ['To objętość brutto.'],
      details: {
        net: 100,
        band: 'medium',
        band_label: 'Średnie (101-250 l)',
      },
    };

    const view = mapCalculatorResultView(response);
    expect(view.isMissingData).toBe(false);
    expect(view.formattedValue).toBe('112 l');
    expect(view.formulaName).toContain('prostopadłościanu');
    expect(view.extraRows).toEqual([
      { label: 'Po odjęciu', value: '100 l' },
      { label: 'Pasmo wielkości', value: 'Średnie (101-250 l)' },
    ]);
  });

  it('pokazuje „brak danych” dla wyniku CO2 przy innych buforach', () => {
    const response: CalculatorResponseData = {
      calculator: 'co2',
      formula_name: 'Przybliżenie CO2 ze wzoru węglanowego KH/pH',
      status: 'brak danych',
      value: null,
      unit: 'mg/l',
      steps: [],
      notes: ['Inne bufory zniekształcają oszacowanie.'],
      details: {},
    };

    const view = mapCalculatorResultView(response);
    expect(view.isMissingData).toBe(true);
    expect(view.formattedValue).toBe('brak danych');
    expect(view.notes).toHaveLength(1);
  });
});

describe('mapowanie odpowiedzi parsera Asystenta', () => {
  const userTanks = [
    { id: 10, name: 'Salon 120 l' },
    { id: 22, name: 'Krewetkarium' },
  ];

  it('mapuje pomiar z wieloma odczytami i dopasowuje nazwany zbiornik', () => {
    const parsed: AssistantParseData = {
      intent: 'pomiar',
      query: {
        intent: 'pomiar',
        readings: [
          { param: 'ph', value: 7.4 },
          { param: 'kh', value: 6 },
        ],
        method: 'drop',
        tank_mention: 'krewetkarium',
      },
      matched_records: [],
      ambiguities: [],
      notice: null,
    };

    const view = mapAssistantParseView(parsed, userTanks);

    expect(view.intentLabel).toBe('Zapis pomiaru wody');
    expect(view.summary).toContain('Krewetkarium');
    expect(view.primaryAction).toEqual({
      kind: 'measure',
      tankId: 22,
      tankName: 'Krewetkarium',
      label: 'Przejdź do pomiaru (Krewetkarium)',
      params: {
        id: '22',
        ph: '7,4',
        kh: '6',
        method: 'drop',
      },
    });
  });

  it('kieruje do zbiorników, gdy pomiar nie ma zapisanego zbiornika na koncie', () => {
    const parsed: AssistantParseData = {
      intent: 'pomiar',
      query: { intent: 'pomiar', param: 'no3', value: 25, method: null, tank_mention: null },
      matched_records: [],
      ambiguities: [],
      notice: null,
    };

    const view = mapAssistantParseView(parsed, []);
    expect(view.primaryAction).toEqual({
      kind: 'tanks',
      label: 'Dodaj zbiornik, aby zapisać pomiar',
    });
  });

  it('mapuje kalkulator CO2 z parametrami do ekranu kalkulatorów', () => {
    const parsed: AssistantParseData = {
      intent: 'kalkulator',
      query: {
        intent: 'kalkulator',
        calc_kind: 'co2',
        dimensions_cm: null,
        kh: 5,
        ph: 6.8,
        no3: null,
        po4: null,
        dose_amount: null,
        dose_per_liters: null,
        volume_l: null,
      },
      matched_records: [],
      ambiguities: [],
      notice: null,
    };

    const view = mapAssistantParseView(parsed, userTanks);
    expect(view.intentLabel).toBe('Kalkulator: Oszacowanie CO2');
    expect(view.primaryAction).toEqual({
      kind: 'calculator',
      label: 'Otwórz kalkulator: Oszacowanie CO2',
      params: {
        calc: 'co2',
        kh: '5',
        ph: '6,8',
      },
    });
  });

  it('mapuje sprawdzenie zgodności z dopasowanymi gatunkami na ekran Doradcy', () => {
    const parsed: AssistantParseData = {
      intent: 'sprawdz_zgodnosc',
      query: {
        intent: 'sprawdz_zgodnosc',
        species_mentions: ['neonki innesa', 'bojownikiem'],
        volume_l: 60,
        ph: null,
        temp_c: null,
        use_active_tank: false,
      },
      matched_records: [
        { area: 'fauna', id: 'FN0011', name: 'Neon Innesa', mention: 'neonki innesa', confidence: 0.95 },
        { area: 'fauna', id: 'FN0090', name: 'Bojownik Syjamski', mention: 'bojownikiem', confidence: 0.9 },
      ],
      ambiguities: [],
      notice: null,
    };

    const view = mapAssistantParseView(parsed, userTanks);
    expect(view.primaryAction).toEqual({
      kind: 'advisor',
      label: 'Sprawdź zgodność w Doradcy',
      params: {
        species: 'FN0011,FN0090',
        volume: '60',
      },
    });
  });

  it('mapuje pojedynczy pewny rekord w szukaniu produktu na kartę rekordu', () => {
    const parsed: AssistantParseData = {
      intent: 'szukaj_produktu',
      query: {
        intent: 'szukaj_produktu',
        query: 'Neon Innesa',
        area: 'fauna',
        ean: null,
      },
      matched_records: [
        { area: 'fauna', id: 'FN0011', name: 'Neon Innesa', mention: 'Neon Innesa', confidence: 1.0 },
      ],
      ambiguities: [],
      notice: null,
    };

    const view = mapAssistantParseView(parsed, userTanks);
    expect(view.primaryAction).toEqual({
      kind: 'catalog_record',
      area: 'fauna',
      id: 'FN0011',
      label: 'Otwórz kartę: Neon Innesa',
    });
    expect(view.secondaryActions).toHaveLength(1);
  });

  it('blokuje zapytanie poza zakresem (diagnoza/leki) bez akcji przejścia', () => {
    const parsed: AssistantParseData = {
      intent: 'poza_zakresem',
      query: {
        intent: 'poza_zakresem',
        reason: 'diagnosis_or_treatment',
      },
      matched_records: [],
      ambiguities: [],
      notice: 'Brak danych w bazie Aikwarium. Aplikacja nie stawia diagnoz ani nie podaje dawek leków.',
    };

    const view = mapAssistantParseView(parsed, userTanks);
    expect(view.isBlocked).toBe(true);
    expect(view.notice).toContain('Brak danych w bazie Aikwarium');
    expect(view.primaryAction).toEqual({ kind: 'none', label: null });
  });

  it('mapuje nieznane zapytanie z zachowaniem prośby o doprecyzowanie', () => {
    const parsed: AssistantParseData = {
      intent: 'unknown',
      query: { intent: 'unknown' },
      matched_records: [],
      ambiguities: [
        {
          field: 'intent',
          code: 'unclear_intent',
          message: 'Nie rozpoznałem zadania.',
        },
      ],
      notice: null,
    };

    const view = mapAssistantParseView(parsed, userTanks);
    expect(view.primaryAction.kind).toBe('none');
    expect(view.ambiguities).toHaveLength(1);
  });
});
