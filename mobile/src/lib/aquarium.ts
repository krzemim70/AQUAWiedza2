import type {
  MeasurementMethodValue,
  MeasurementParamKey,
  MeasurementValuesMap,
  TankDetail,
  TankSummary,
  TankTypeValue,
} from '@/lib/api';
import { displayOrMissing, formatDateTimePl } from '@/lib/plan';

export const TANK_TYPES: readonly TankTypeValue[] = [
  'Ogólne / Towarzyskie',
  'Roślinne',
  'Nano / Krewetkarium',
  'Biotop Twardowodny (Malawi/Tanganika)',
  'Specjalistyczne',
] as const;

export type MeasurementMethodOption = {
  value: MeasurementMethodValue;
  label: string;
};

export const MEASUREMENT_METHODS: readonly MeasurementMethodOption[] = [
  { value: 'drop', label: 'Test kropelkowy' },
  { value: 'strip', label: 'Pasek' },
  { value: 'meter', label: 'Miernik' },
  { value: 'sensor', label: 'Czujnik' },
] as const;

export type MeasurementParamDefinition = {
  key: MeasurementParamKey;
  label: string;
  shortLabel: string;
  unit: string;
  decimals: number;
  max: number;
  placeholder: string;
};

export const MEASUREMENT_PARAMS: readonly MeasurementParamDefinition[] = [
  {
    key: 'ph',
    label: 'pH',
    shortLabel: 'pH',
    unit: '',
    decimals: 2,
    max: 99.99,
    placeholder: 'np. 7,0',
  },
  {
    key: 'temp_c',
    label: 'Temperatura (°C)',
    shortLabel: 'Temp.',
    unit: '°C',
    decimals: 1,
    max: 99.9,
    placeholder: 'np. 24,5',
  },
  {
    key: 'kh',
    label: 'KH',
    shortLabel: 'KH',
    unit: 'dKH',
    decimals: 1,
    max: 9999.9,
    placeholder: 'np. 4,0',
  },
  {
    key: 'gh',
    label: 'GH',
    shortLabel: 'GH',
    unit: 'dGH',
    decimals: 1,
    max: 9999.9,
    placeholder: 'np. 8,0',
  },
  {
    key: 'no3',
    label: 'NO3 (mg/l)',
    shortLabel: 'NO3',
    unit: 'mg/l',
    decimals: 1,
    max: 99999.9,
    placeholder: 'np. 15',
  },
  {
    key: 'po4',
    label: 'PO4 (mg/l)',
    shortLabel: 'PO4',
    unit: 'mg/l',
    decimals: 3,
    max: 999.999,
    placeholder: 'np. 0,5',
  },
  {
    key: 'no2',
    label: 'NO2 (mg/l)',
    shortLabel: 'NO2',
    unit: 'mg/l',
    decimals: 3,
    max: 999.999,
    placeholder: 'np. 0',
  },
  {
    key: 'nh4',
    label: 'NH4 (mg/l)',
    shortLabel: 'NH4',
    unit: 'mg/l',
    decimals: 3,
    max: 999.999,
    placeholder: 'np. 0',
  },
  {
    key: 'ec_us_cm',
    label: 'Przewodność (µS/cm)',
    shortLabel: 'EC',
    unit: 'µS/cm',
    decimals: 1,
    max: 999999.9,
    placeholder: 'np. 320',
  },
] as const;

const SIZE_BAND_LABELS: Record<string, string> = {
  nano: 'Nano (< 40 l)',
  small: 'Małe (40-100 l)',
  medium: 'Średnie (101-250 l)',
  large: 'Duże (251-500 l)',
  huge: 'Bardzo duże (> 500 l)',
};

const METHOD_LABELS: Record<string, string> = {
  strip: 'Pasek',
  drop: 'Test kropelkowy',
  meter: 'Miernik',
  sensor: 'Czujnik',
};

export type ParseDecimalResult =
  | { ok: true; value: number | null }
  | { ok: false; error: string };

export function parsePolishDecimal(
  raw: string,
  options: { decimals?: number; min?: number; max?: number } = {}
): ParseDecimalResult {
  const trimmed = raw.trim();
  if (trimmed === '') {
    return { ok: true, value: null };
  }

  const normalized = trimmed.replace(/\s+/g, '').replace(',', '.');
  if (!/^-?\d+(?:\.\d+)?$/.test(normalized)) {
    return { ok: false, error: 'Wpisz poprawną liczbę.' };
  }

  const min = options.min ?? 0;
  if (normalized.startsWith('-')) {
    return { ok: false, error: `Wartość nie może być mniejsza niż ${formatNumberPl(min)}.` };
  }

  if (typeof options.decimals === 'number') {
    const parts = normalized.split('.');
    if (parts[1] && parts[1].length > options.decimals) {
      return {
        ok: false,
        error:
          options.decimals === 0
            ? 'Wpisz liczbę całkowitą.'
            : `Maksymalnie ${options.decimals} miejsca po przecinku.`,
      };
    }
  }

  const parsed = Number(normalized);
  if (!Number.isFinite(parsed)) {
    return { ok: false, error: 'Wpisz poprawną liczbę.' };
  }

  if (parsed < min) {
    return { ok: false, error: `Wartość nie może być mniejsza niż ${formatNumberPl(min)}.` };
  }

  if (typeof options.max === 'number' && parsed > options.max) {
    return { ok: false, error: `Wartość nie może przekraczać ${formatNumberPl(options.max)}.` };
  }

  return { ok: true, value: parsed };
}

export type ParseVolumeResult =
  | { ok: true; value: number }
  | { ok: false; error: string };

export function parseVolumeLiters(raw: string): ParseVolumeResult {
  const trimmed = raw.trim();
  if (trimmed === '') {
    return { ok: false, error: 'Podaj litraż zbiornika.' };
  }
  const compact = trimmed.replace(/\s+/g, '');
  if (!/^\d+$/.test(compact)) {
    return { ok: false, error: 'Litraż musi być dodatnią liczbą całkowitą.' };
  }
  const liters = Number.parseInt(compact, 10);
  if (!Number.isFinite(liters) || liters <= 0) {
    return { ok: false, error: 'Litraż musi być większy od zera.' };
  }
  return { ok: true, value: liters };
}

export function formatNumberPl(
  value: number | null | undefined,
  maxFractionDigits = 3
): string {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    return 'brak danych';
  }
  const fixed = Number(value.toFixed(maxFractionDigits));
  return String(fixed).replace('.', ',');
}

export function formatSignedDeltaPl(value: number | null | undefined): string {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    return 'brak danych';
  }
  const sign = value > 0 ? '+' : '';
  return `${sign}${formatNumberPl(value, 3)}`;
}

export function mapSizeBandLabel(
  sizeBand?: string | null,
  apiLabel?: string | null
): string {
  if (typeof apiLabel === 'string' && apiLabel.trim() !== '') {
    return apiLabel.trim();
  }
  if (typeof sizeBand === 'string' && sizeBand.trim() !== '') {
    const key = sizeBand.trim().toLowerCase();
    return SIZE_BAND_LABELS[key] ?? sizeBand.trim();
  }
  return 'brak danych';
}

export function formatMethodLabelOrNull(method?: string | null): string | null {
  if (typeof method !== 'string' || method.trim() === '') {
    return null;
  }
  const key = method.trim().toLowerCase();
  return METHOD_LABELS[key] ?? method.trim();
}

export function mapMethodLabel(method?: string | null): string {
  return formatMethodLabelOrNull(method) ?? 'brak danych';
}

export function mapVolumeLabel(volumeLiters?: number | null): string {
  if (typeof volumeLiters !== 'number' || !Number.isFinite(volumeLiters) || volumeLiters <= 0) {
    return 'brak danych';
  }
  return `${Math.round(volumeLiters)} l`;
}

export type ReadingEntry = {
  key: MeasurementParamKey;
  label: string;
  shortLabel: string;
  value: number;
  formattedValue: string;
};

export function extractMeasurementReadings(
  values?: Partial<MeasurementValuesMap> | null
): ReadingEntry[] {
  if (!values) {
    return [];
  }
  const entries: ReadingEntry[] = [];
  for (const def of MEASUREMENT_PARAMS) {
    const raw = values[def.key];
    if (typeof raw === 'number' && Number.isFinite(raw)) {
      const numText = formatNumberPl(raw, def.decimals);
      const formattedValue = def.unit ? `${numText} ${def.unit}` : numText;
      entries.push({
        key: def.key,
        label: def.label,
        shortLabel: def.shortLabel,
        value: raw,
        formattedValue,
      });
    }
  }
  return entries;
}

export type TankSummaryView = {
  readOnly: boolean;
  readOnlyMessage: string | null;
  id: number;
  name: string;
  typeLabel: string;
  volumeLiters: number | null;
  volumeLabel: string;
  sizeBandLabel: string;
  hasLatestMeasurement: boolean;
  latestMeasurementDate: string;
  latestMethod: string | null;
  latestMethodLabel: string;
  latestReadings: ReadingEntry[];
};

export function mapTankSummaryView(tank: TankSummary): TankSummaryView {
  const latest = tank.latest_measurement;
  const readings = extractMeasurementReadings(latest?.values);
  const latestMethod = latest ? formatMethodLabelOrNull(latest.method) : null;

  return {
    id: tank.id,
    readOnly: tank.read_only === true,
    readOnlyMessage: tank.read_only ? (tank.read_only_message ?? null) : null,
    name: displayOrMissing(tank.name),
    typeLabel: displayOrMissing(tank.type),
    volumeLiters: tank.volume_liters,
    volumeLabel: mapVolumeLabel(tank.volume_liters),
    sizeBandLabel: mapSizeBandLabel(tank.size_band, tank.size_band_label),
    hasLatestMeasurement: latest !== null,
    latestMeasurementDate: latest ? formatDateTimePl(latest.measured_at) : 'brak danych',
    latestMethod,
    latestMethodLabel: latestMethod ?? 'brak danych',
    latestReadings: readings,
  };
}

export type TankLivestockView = {
  id: number;
  areaLabel: string;
  catalogId: string;
  name: string;
  quantity: number;
};

export type TankEquipmentView = {
  id: number;
  catalogId: string;
  name: string;
  quantity: number;
  installedOn: string | null;
};

export type TankDetailView = TankSummaryView & {
  notes: string | null;
  livestock: TankLivestockView[];
  equipment: TankEquipmentView[];
};

export function mapTankDetailView(tank: TankDetail): TankDetailView {
  const summary = mapTankSummaryView(tank);

  return {
    ...summary,
    notes: tank.notes && tank.notes.trim() !== '' ? tank.notes.trim() : null,
    livestock: (tank.livestock ?? []).map((item) => ({
      id: item.id,
      areaLabel: item.area === 'flora' ? 'Roślina' : item.area === 'fauna' ? 'Fauna' : displayOrMissing(item.area),
      catalogId: item.catalog_id,
      name: displayOrMissing(item.name),
      quantity: item.quantity,
    })),
    equipment: (tank.equipment ?? []).map((item) => ({
      id: item.id,
      catalogId: item.catalog_id,
      name: displayOrMissing(item.name),
      quantity: item.quantity,
      installedOn: item.installed_on && item.installed_on.trim() !== '' ? item.installed_on : null,
    })),
  };
}

export function formatDateInputLocal(date: Date): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  const hours = String(date.getHours()).padStart(2, '0');
  const minutes = String(date.getMinutes()).padStart(2, '0');
  return `${year}-${month}-${day} ${hours}:${minutes}`;
}

export function parseDateInputLocal(raw: string): string | null {
  const trimmed = raw.trim();
  if (trimmed === '') {
    return null;
  }

  const localMatch = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/.exec(trimmed);
  if (localMatch) {
    const year = Number(localMatch[1]);
    const month = Number(localMatch[2]);
    const day = Number(localMatch[3]);
    const hours = localMatch[4] !== undefined ? Number(localMatch[4]) : 0;
    const minutes = localMatch[5] !== undefined ? Number(localMatch[5]) : 0;
    const seconds = localMatch[6] !== undefined ? Number(localMatch[6]) : 0;

    if (
      month < 1 ||
      month > 12 ||
      day < 1 ||
      day > 31 ||
      hours < 0 ||
      hours > 23 ||
      minutes < 0 ||
      minutes > 59 ||
      seconds < 0 ||
      seconds > 59
    ) {
      return null;
    }

    const parsed = new Date(year, month - 1, day, hours, minutes, seconds);
    if (
      Number.isNaN(parsed.getTime()) ||
      parsed.getFullYear() !== year ||
      parsed.getMonth() !== month - 1 ||
      parsed.getDate() !== day
    ) {
      return null;
    }
    return parsed.toISOString();
  }

  const isoDate = new Date(trimmed);
  if (Number.isNaN(isoDate.getTime())) {
    return null;
  }
  return isoDate.toISOString();
}

export function formatShortDatePl(iso?: string | null): string {
  if (typeof iso !== 'string' || iso.trim() === '') {
    return 'brak danych';
  }
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return 'brak danych';
  }
  const day = String(date.getDate()).padStart(2, '0');
  const month = String(date.getMonth() + 1).padStart(2, '0');
  return `${day}.${month}`;
}
