import type {
  AssistantAmbiguity,
  AssistantMatchedRecord,
  AssistantParseData,
  TankSummary,
} from '@/lib/api';
import { formatNumberPl, mapMethodLabel, MEASUREMENT_PARAMS } from '@/lib/aquarium';
import { foldPolish, mapCatalogAreaLabel } from '@/lib/knowledgeBundle';

export const ASSISTANT_EXAMPLE_PROMPTS: readonly string[] = [
  'Policz CO2 dla KH 5 i pH 6,8',
  'Zmierzyłem azotany, wyszło NO3 25',
  'Czy neonki innesa mogą być razem z bojownikiem w 60l?',
  'Znajdź grzałkę z termostatem',
] as const;

const INTENT_LABELS: Record<string, string> = {
  dobor_obsady: 'Dobór obsady',
  sprawdz_zgodnosc: 'Sprawdzenie zgodności obsady',
  pomiar: 'Zapis pomiaru wody',
  zapas: 'Moje zapasy',
  przypomnienie: 'Przypomnienie',
  kalkulator: 'Kalkulator',
  szukaj_produktu: 'Wyszukiwanie w katalogu',
  poza_zakresem: 'Poza zakresem bazy wiedzy',
  unknown: 'Niejasne zapytanie',
};

const CALC_KIND_LABELS: Record<string, string> = {
  volume: 'Objętość zbiornika',
  dosage: 'Dawkowanie',
  co2: 'Oszacowanie CO2',
  redfield: 'Stosunek Redfielda',
  stocking: 'Wskaźnik obsady',
};

const SUPPLY_ACTION_LABELS: Record<string, string> = {
  check: 'Sprawdź stan zapasu',
  add: 'Dodaj zapas',
  use: 'Zapisz użycie dawki',
  restock: 'Otwórz nowe opakowanie',
  buy: 'Zamów ponownie',
};

const REMINDER_KIND_LABELS: Record<string, string> = {
  water_change: 'Podmiana wody',
  water_test: 'Badanie wody',
  filter_cleaning: 'Czyszczenie filtra',
  fertilization: 'Nawożenie',
  other: 'Inna czynność',
};

export type AssistantParamChip = {
  label: string;
  value: string;
};

export type AssistantActionTarget =
  | {
      kind: 'measure';
      tankId: number;
      tankName: string;
      label: string;
      params: Record<string, string>;
    }
  | {
      kind: 'tanks';
      label: string;
    }
  | {
      kind: 'calculator';
      label: string;
      params: Record<string, string>;
    }
  | {
      kind: 'advisor';
      label: string;
      params: Record<string, string>;
    }
  | {
      kind: 'catalog_record';
      area: string;
      id: string;
      label: string;
    }
  | {
      kind: 'catalog_search';
      label: string;
      params: Record<string, string>;
    }
  | {
      kind: 'scanner';
      label: string;
      params: Record<string, string>;
    }
  | {
      kind: 'supplies';
      label: string;
    }
  | {
      kind: 'none';
      label: null;
    };

export type AssistantParseView = {
  intent: string;
  intentLabel: string;
  summary: string;
  params: AssistantParamChip[];
  matchedRecords: AssistantMatchedRecord[];
  ambiguities: AssistantAmbiguity[];
  notice: string | null;
  isBlocked: boolean;
  primaryAction: AssistantActionTarget;
  secondaryActions: AssistantActionTarget[];
};

export function mapAssistantIntentLabel(intent?: string | null): string {
  if (typeof intent !== 'string' || intent.trim() === '') {
    return 'brak danych';
  }
  return INTENT_LABELS[intent.trim()] ?? intent.trim();
}

function asNumber(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function asString(value: unknown): string | null {
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
}

function asNumberRangeText(value: unknown, suffix = ''): string | null {
  if (typeof value === 'number' && Number.isFinite(value)) {
    return `${formatNumberPl(value, 2)}${suffix}`;
  }
  if (
    Array.isArray(value) &&
    value.length === 2 &&
    typeof value[0] === 'number' &&
    typeof value[1] === 'number'
  ) {
    return `${formatNumberPl(value[0], 2)}-${formatNumberPl(value[1], 2)}${suffix}`;
  }
  return null;
}

function paramShortLabel(paramKey: string): string {
  const def = MEASUREMENT_PARAMS.find((item) => item.key === paramKey);
  return def ? def.shortLabel : paramKey.toUpperCase();
}

function paramUnit(paramKey: string): string {
  const def = MEASUREMENT_PARAMS.find((item) => item.key === paramKey);
  return def?.unit ? ` ${def.unit}` : '';
}

export function findMatchingTankForMention(
  tanks: readonly Pick<TankSummary, 'id' | 'name'>[],
  mention: string | null
): Pick<TankSummary, 'id' | 'name'> | null {
  if (tanks.length === 0) {
    return null;
  }
  if (mention && mention.trim() !== '') {
    const foldedMention = foldPolish(mention.trim());
    const exact = tanks.find((tank) => foldPolish(tank.name) === foldedMention);
    if (exact) {
      return exact;
    }
    const partial = tanks.find((tank) => {
      const foldedName = foldPolish(tank.name);
      return foldedName.includes(foldedMention) || foldedMention.includes(foldedName);
    });
    if (partial) {
      return partial;
    }
  }
  return tanks[0] ?? null;
}

function extractMeasurementReadings(
  query: Record<string, unknown>
): Array<{ param: string; value: number }> {
  const rawList = query.readings;
  if (Array.isArray(rawList)) {
    const items: Array<{ param: string; value: number }> = [];
    for (const entry of rawList) {
      if (entry && typeof entry === 'object') {
        const param = asString((entry as { param?: unknown }).param);
        const value = asNumber((entry as { value?: unknown }).value);
        if (param && value !== null) {
          items.push({ param, value });
        }
      }
    }
    if (items.length > 0) {
      return items;
    }
  }

  const singleParam = asString(query.param);
  const singleValue = asNumber(query.value);
  if (singleParam && singleValue !== null) {
    return [{ param: singleParam, value: singleValue }];
  }
  return [];
}

export function mapAssistantParseView(
  data: AssistantParseData,
  tanks: readonly Pick<TankSummary, 'id' | 'name'>[] = []
): AssistantParseView {
  const intent = data.intent;
  const query = data.query ?? {};
  const matchedRecords = Array.isArray(data.matched_records) ? data.matched_records : [];
  const ambiguities = Array.isArray(data.ambiguities) ? data.ambiguities : [];
  const notice = asString(data.notice);
  const intentLabel = mapAssistantIntentLabel(intent);
  const params: AssistantParamChip[] = [];
  const secondaryActions: AssistantActionTarget[] = [];

  if (intent === 'poza_zakresem') {
    return {
      intent,
      intentLabel,
      summary: 'Zapytanie poza zakresem bazy wiedzy Aikwarium.',
      params: [],
      matchedRecords: [],
      ambiguities,
      notice: notice ?? 'Brak danych w bazie Aikwarium.',
      isBlocked: true,
      primaryAction: { kind: 'none', label: null },
      secondaryActions: [],
    };
  }

  if (intent === 'pomiar') {
    const readings = extractMeasurementReadings(query);
    const method = asString(query.method);
    const tankMention = asString(query.tank_mention);
    const targetTank = findMatchingTankForMention(tanks, tankMention);

    for (const reading of readings) {
      params.push({
        label: paramShortLabel(reading.param),
        value: `${formatNumberPl(reading.value, 3)}${paramUnit(reading.param)}`,
      });
    }
    if (readings.length === 0) {
      const mentionedParam = asString(query.param);
      if (mentionedParam) {
        params.push({ label: 'Parametr', value: paramShortLabel(mentionedParam) });
      }
    }
    if (method) {
      params.push({ label: 'Metoda', value: mapMethodLabel(method) });
    }
    if (tankMention) {
      params.push({ label: 'Zbiornik', value: tankMention });
    }

    const summaryParts = readings.map(
      (r) => `${paramShortLabel(r.param)} = ${formatNumberPl(r.value, 3)}${paramUnit(r.param)}`
    );
    const summary =
      summaryParts.length > 0
        ? `Zrozumiałem: zapisz pomiar ${summaryParts.join(', ')}${
            targetTank ? ` w zbiorniku ${targetTank.name}` : ''
          }.`
        : 'Zrozumiałem: chcesz zapisać pomiar wody.';

    if (targetTank) {
      const routeParams: Record<string, string> = { id: String(targetTank.id) };
      for (const reading of readings) {
        routeParams[reading.param] = formatNumberPl(reading.value, 3);
      }
      if (method) {
        routeParams.method = method;
      }
      return {
        intent,
        intentLabel,
        summary,
        params,
        matchedRecords,
        ambiguities,
        notice,
        isBlocked: false,
        primaryAction: {
          kind: 'measure',
          tankId: targetTank.id,
          tankName: targetTank.name,
          label: `Przejdź do pomiaru (${targetTank.name})`,
          params: routeParams,
        },
        secondaryActions: [],
      };
    }

    return {
      intent,
      intentLabel,
      summary,
      params,
      matchedRecords,
      ambiguities,
      notice,
      isBlocked: false,
      primaryAction: {
        kind: 'tanks',
        label: 'Dodaj zbiornik, aby zapisać pomiar',
      },
      secondaryActions: [],
    };
  }

  if (intent === 'kalkulator') {
    const calcKind = asString(query.calc_kind) ?? 'volume';
    const calcLabel = CALC_KIND_LABELS[calcKind] ?? calcKind;
    params.push({ label: 'Kalkulator', value: calcLabel });

    const routeParams: Record<string, string> = { calc: calcKind };
    const dims = query.dimensions_cm;
    if (
      Array.isArray(dims) &&
      dims.length === 3 &&
      typeof dims[0] === 'number' &&
      typeof dims[1] === 'number' &&
      typeof dims[2] === 'number'
    ) {
      params.push({
        label: 'Wymiary',
        value: `${formatNumberPl(dims[0], 1)} x ${formatNumberPl(dims[1], 1)} x ${formatNumberPl(dims[2], 1)} cm`,
      });
      routeParams.length = formatNumberPl(dims[0], 1);
      routeParams.width = formatNumberPl(dims[1], 1);
      routeParams.height = formatNumberPl(dims[2], 1);
    }

    const kh = asNumber(query.kh);
    if (kh !== null) {
      params.push({ label: 'KH', value: `${formatNumberPl(kh, 2)} dKH` });
      routeParams.kh = formatNumberPl(kh, 2);
    }
    const ph = asNumber(query.ph);
    if (ph !== null) {
      params.push({ label: 'pH', value: formatNumberPl(ph, 2) });
      routeParams.ph = formatNumberPl(ph, 2);
    }
    const no3 = asNumber(query.no3);
    if (no3 !== null) {
      params.push({ label: 'NO3', value: `${formatNumberPl(no3, 2)} mg/l` });
      routeParams.no3 = formatNumberPl(no3, 2);
    }
    const po4 = asNumber(query.po4);
    if (po4 !== null) {
      params.push({ label: 'PO4', value: `${formatNumberPl(po4, 3)} mg/l` });
      routeParams.po4 = formatNumberPl(po4, 3);
    }
    const doseAmount = asNumber(query.dose_amount);
    if (doseAmount !== null) {
      params.push({ label: 'Dawka', value: formatNumberPl(doseAmount, 2) });
      routeParams.dose = formatNumberPl(doseAmount, 2);
    }
    const dosePerLiters = asNumber(query.dose_per_liters);
    if (dosePerLiters !== null) {
      params.push({ label: 'Na litrów', value: `${formatNumberPl(dosePerLiters, 1)} l` });
      routeParams.labelVolume = formatNumberPl(dosePerLiters, 1);
    }
    const volumeL = asNumber(query.volume_l);
    if (volumeL !== null) {
      params.push({ label: 'Litraż', value: `${formatNumberPl(volumeL, 0)} l` });
      routeParams.volume = formatNumberPl(volumeL, 0);
    }

    return {
      intent,
      intentLabel: `Kalkulator: ${calcLabel}`,
      summary: `Zrozumiałem: uruchom kalkulator (${calcLabel}).`,
      params,
      matchedRecords,
      ambiguities,
      notice,
      isBlocked: false,
      primaryAction: {
        kind: 'calculator',
        label: `Otwórz kalkulator: ${calcLabel}`,
        params: routeParams,
      },
      secondaryActions: [],
    };
  }

  if (intent === 'sprawdz_zgodnosc') {
    const volumeL = asNumber(query.volume_l);
    const ph = asNumber(query.ph);
    const tempC = asNumber(query.temp_c);
    const useActiveTank = Boolean(query.use_active_tank);
    const mentions = Array.isArray(query.species_mentions)
      ? query.species_mentions.filter((m): m is string => typeof m === 'string' && m.trim() !== '')
      : [];

    if (mentions.length > 0) {
      params.push({ label: 'Gatunki', value: mentions.join(', ') });
    }
    if (volumeL !== null) {
      params.push({ label: 'Litraż', value: `${formatNumberPl(volumeL, 0)} l` });
    }
    if (ph !== null) {
      params.push({ label: 'pH', value: formatNumberPl(ph, 2) });
    }
    if (tempC !== null) {
      params.push({ label: 'Temperatura', value: `${formatNumberPl(tempC, 1)} °C` });
    }

    const routeParams: Record<string, string> = {};
    const uniqueIds = Array.from(
      new Set(
        matchedRecords
          .filter((item) => item.area === 'fauna' || item.area === 'flora')
          .map((item) => item.id)
      )
    );
    if (uniqueIds.length > 0) {
      routeParams.species = uniqueIds.join(',');
    }
    if (volumeL !== null) {
      routeParams.volume = String(Math.round(volumeL));
    }
    if (useActiveTank && tanks[0]) {
      routeParams.tankId = String(tanks[0].id);
    }

    return {
      intent,
      intentLabel,
      summary:
        mentions.length > 0
          ? `Zrozumiałem: sprawdź zgodność obsady (${mentions.join(', ')}).`
          : 'Zrozumiałem: sprawdź zgodność obsady w Doradcy.',
      params,
      matchedRecords,
      ambiguities,
      notice,
      isBlocked: false,
      primaryAction: {
        kind: 'advisor',
        label: 'Sprawdź zgodność w Doradcy',
        params: routeParams,
      },
      secondaryActions: [],
    };
  }

  if (intent === 'dobor_obsady') {
    const area = asString(query.area);
    const volumeL = asNumber(query.volume_l);
    const phText = asNumberRangeText(query.ph);
    const tempText = asNumberRangeText(query.temp_c, ' °C');
    const tankType = asString(query.tank_type);
    const excludes = Array.isArray(query.exclude_mentions)
      ? query.exclude_mentions.filter((x): x is string => typeof x === 'string' && x.trim() !== '')
      : [];

    if (area) {
      params.push({ label: 'Obszar', value: mapCatalogAreaLabel(area) });
    }
    if (volumeL !== null) {
      params.push({ label: 'Litraż', value: `${formatNumberPl(volumeL, 0)} l` });
    }
    if (phText) {
      params.push({ label: 'pH', value: phText });
    }
    if (tempText) {
      params.push({ label: 'Temperatura', value: tempText });
    }
    if (tankType) {
      params.push({ label: 'Typ akwarium', value: tankType });
    }
    if (excludes.length > 0) {
      params.push({ label: 'Wykluczenia', value: excludes.join(', ') });
    }

    const catalogParams: Record<string, string> = {};
    if (area) {
      catalogParams.area = area;
    }

    const advisorParams: Record<string, string> = {};
    if (volumeL !== null) {
      advisorParams.volume = String(Math.round(volumeL));
    }
    if (tanks[0]) {
      advisorParams.tankId = String(tanks[0].id);
    }

    secondaryActions.push({
      kind: 'advisor',
      label: 'Otwórz Doradcę',
      params: advisorParams,
    });

    return {
      intent,
      intentLabel,
      summary: `Zrozumiałem: dobór ${area ? mapCatalogAreaLabel(area).toLowerCase() : 'obsady'}${
        volumeL !== null ? ` dla akwarium ${formatNumberPl(volumeL, 0)} l` : ''
      }.`,
      params,
      matchedRecords,
      ambiguities,
      notice,
      isBlocked: false,
      primaryAction: {
        kind: 'catalog_search',
        label: 'Przeglądaj katalog',
        params: catalogParams,
      },
      secondaryActions,
    };
  }

  if (intent === 'szukaj_produktu') {
    const searchQuery = asString(query.query) ?? '';
    const area = asString(query.area);
    const ean = asString(query.ean);

    if (searchQuery) {
      params.push({ label: 'Fraza', value: searchQuery });
    }
    if (area) {
      params.push({ label: 'Obszar', value: mapCatalogAreaLabel(area) });
    }
    if (ean) {
      params.push({ label: 'EAN', value: ean });
    }

    const catalogParams: Record<string, string> = {};
    if (searchQuery) {
      catalogParams.q = searchQuery;
    }
    if (area) {
      catalogParams.area = area;
    }

    const singleMatch = matchedRecords.length === 1 ? matchedRecords[0] : null;
    if (singleMatch && singleMatch.confidence >= 0.85) {
      secondaryActions.push({
        kind: 'catalog_search',
        label: 'Zobacz wszystkie wyniki w katalogu',
        params: catalogParams,
      });
      return {
        intent,
        intentLabel,
        summary: `Zrozumiałem: otwórz kartę „${singleMatch.name}”.`,
        params,
        matchedRecords,
        ambiguities,
        notice,
        isBlocked: false,
        primaryAction: {
          kind: 'catalog_record',
          area: singleMatch.area,
          id: singleMatch.id,
          label: `Otwórz kartę: ${singleMatch.name}`,
        },
        secondaryActions,
      };
    }

    return {
      intent,
      intentLabel,
      summary: searchQuery
        ? `Zrozumiałem: wyszukaj w katalogu „${searchQuery}”.`
        : 'Zrozumiałem: otwórz wyszukiwarkę katalogu.',
      params,
      matchedRecords,
      ambiguities,
      notice,
      isBlocked: false,
      primaryAction: {
        kind: 'catalog_search',
        label: 'Szukaj w katalogu',
        params: catalogParams,
      },
      secondaryActions,
    };
  }

  if (intent === 'zapas') {
    const action = asString(query.action) ?? 'check';
    const ean = asString(query.ean);
    const productMention = asString(query.product_mention);
    const packageAmount = asNumber(query.package_amount);
    const unit = asString(query.unit);

    params.push({ label: 'Akcja', value: SUPPLY_ACTION_LABELS[action] ?? action });
    if (ean) {
      params.push({ label: 'EAN', value: ean });
    }
    if (productMention) {
      params.push({ label: 'Produkt', value: productMention });
    }
    if (packageAmount !== null) {
      params.push({
        label: 'Opakowanie',
        value: unit ? `${formatNumberPl(packageAmount, 2)} ${unit}` : formatNumberPl(packageAmount, 2),
      });
    }

    if (ean) {
      secondaryActions.push({ kind: 'supplies', label: 'Otwórz Moje zapasy' });
      return {
        intent,
        intentLabel,
        summary: `Zrozumiałem: sprawdź produkt po kodzie EAN ${ean}.`,
        params,
        matchedRecords,
        ambiguities,
        notice,
        isBlocked: false,
        primaryAction: {
          kind: 'scanner',
          label: 'Otwórz skaner z tym kodem',
          params: { code: ean },
        },
        secondaryActions,
      };
    }

    return {
      intent,
      intentLabel,
      summary: productMention
        ? `Zrozumiałem: zapas „${productMention}” (${(SUPPLY_ACTION_LABELS[action] ?? action).toLowerCase()}).`
        : 'Zrozumiałem: przejdź do ekranu Moje zapasy.',
      params,
      matchedRecords,
      ambiguities,
      notice,
      isBlocked: false,
      primaryAction: {
        kind: 'supplies',
        label: 'Przejdź do Moich zapasów',
      },
      secondaryActions,
    };
  }

  if (intent === 'przypomnienie') {
    const kind = asString(query.kind);
    const dueInDays = asNumber(query.due_in_days);
    const intervalDays = asNumber(query.interval_days);

    if (kind) {
      params.push({ label: 'Czynność', value: REMINDER_KIND_LABELS[kind] ?? kind });
    }
    if (dueInDays !== null) {
      params.push({ label: 'Termin', value: `za ${Math.round(dueInDays)} dni` });
    }
    if (intervalDays !== null) {
      params.push({ label: 'Powtarzanie', value: `co ${Math.round(intervalDays)} dni` });
    }

    return {
      intent,
      intentLabel,
      summary: 'Zrozumiałem: chcesz ustawić lub sprawdzić przypomnienie.',
      params,
      matchedRecords,
      ambiguities,
      notice:
        notice ??
        'Pełny kalendarz przypomnień cyklicznych pojawi się w kolejnym etapie aplikacji. Ręczny termin dla preparatu możesz ustawić w zakładce Zapasy.',
      isBlocked: false,
      primaryAction: {
        kind: 'supplies',
        label: 'Przejdź do Moich zapasów',
      },
      secondaryActions: [],
    };
  }

  // unknown
  return {
    intent,
    intentLabel,
    summary: 'Nie rozpoznałem jednoznacznej intencji. Doprecyzuj pytanie lub wybierz jedno z narzędzi poniżej.',
    params: [],
    matchedRecords,
    ambiguities,
    notice,
    isBlocked: false,
    primaryAction: { kind: 'none', label: null },
    secondaryActions: [],
  };
}
