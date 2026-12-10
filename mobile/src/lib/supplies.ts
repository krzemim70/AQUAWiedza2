import {
  getOfferWebUrl,
  type BarcodePackageVariant,
  type DeliveryOfferItem,
  type EvidenceItem,
  type SupplyDosage,
  type SupplyEvidence,
  type SupplyItem,
  type SupplyUnitValue,
} from '@/lib/api';
import { formatNumberPl } from '@/lib/aquarium';
import { displayOrMissing } from '@/lib/plan';

export type BarcodeFormat = 'EAN-13' | 'UPC-A';

export type BarcodeValidationResult =
  | { ok: true; code: string; format: BarcodeFormat }
  | { ok: false; error: string };

export const SUPPLY_UNITS: readonly { value: SupplyUnitValue; label: string }[] = [
  { value: 'ml', label: 'ml' },
  { value: 'g', label: 'g' },
  { value: 'szt', label: 'szt.' },
  { value: 'krople', label: 'krople' },
] as const;

export function normalizeBarcodeInput(raw: string): string {
  return raw.trim().replace(/\s+/g, '');
}

/** Cyfra kontrolna GS1 dla ciągu cyfr danych (EAN-13: 12, UPC-A: 11): wagi 3 i 1 od prawej. */
export function computeGs1CheckDigit(dataDigits: string): number {
  let sum = 0;
  const length = dataDigits.length;
  for (let i = 0; i < length; i += 1) {
    const digit = Number(dataDigits[length - 1 - i]);
    sum += digit * (i % 2 === 0 ? 3 : 1);
  }
  return (10 - (sum % 10)) % 10;
}

export function isValidEan13(code: string): boolean {
  if (!/^\d{13}$/.test(code)) {
    return false;
  }
  return Number(code[12]) === computeGs1CheckDigit(code.slice(0, 12));
}

export function isValidUpcA(code: string): boolean {
  if (!/^\d{12}$/.test(code)) {
    return false;
  }
  return Number(code[11]) === computeGs1CheckDigit(code.slice(0, 11));
}

export function validateBarcode(raw: string): BarcodeValidationResult {
  const code = normalizeBarcodeInput(raw);
  if (code === '') {
    return {
      ok: false,
      error: 'Wpisz kod kreskowy EAN-13 (13 cyfr) lub UPC-A (12 cyfr).',
    };
  }
  if (!/^\d+$/.test(code)) {
    return {
      ok: false,
      error: 'Kod kreskowy może zawierać wyłącznie cyfry.',
    };
  }
  if (code.length === 13) {
    if (!isValidEan13(code)) {
      return {
        ok: false,
        error: 'Nieprawidłowa cyfra kontrolna kodu EAN-13.',
      };
    }
    return { ok: true, code, format: 'EAN-13' };
  }
  if (code.length === 12) {
    if (!isValidUpcA(code)) {
      return {
        ok: false,
        error: 'Nieprawidłowa cyfra kontrolna kodu UPC-A.',
      };
    }
    return { ok: true, code, format: 'UPC-A' };
  }
  return {
    ok: false,
    error: 'Obsługiwane są wyłącznie kody EAN-13 (13 cyfr) i UPC-A (12 cyfr).',
  };
}

export function formatPriceGroszePl(grosze?: number | null): string {
  if (typeof grosze !== 'number' || !Number.isFinite(grosze)) {
    return 'brak danych';
  }
  const formatted = (grosze / 100).toFixed(2).replace('.', ',');
  return `${formatted}\u00A0zł`;
}

export function formatDaysRemainingPl(days?: number | null): string {
  if (typeof days !== 'number' || !Number.isFinite(days) || days < 0) {
    return 'brak danych';
  }
  const rounded = Math.round(days);
  if (rounded === 1) {
    return '1 dzień';
  }
  return `${rounded} dni`;
}

export function formatDateOnlyPl(raw?: string | null): string {
  if (typeof raw !== 'string' || raw.trim() === '') {
    return 'brak danych';
  }
  const trimmed = raw.trim();
  const dateOnlyMatch = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);
  if (dateOnlyMatch) {
    return `${dateOnlyMatch[3]}.${dateOnlyMatch[2]}.${dateOnlyMatch[1]}`;
  }
  const parsed = new Date(trimmed);
  if (Number.isNaN(parsed.getTime())) {
    return 'brak danych';
  }
  const day = String(parsed.getDate()).padStart(2, '0');
  const month = String(parsed.getMonth() + 1).padStart(2, '0');
  const year = parsed.getFullYear();
  return `${day}.${month}.${year}`;
}

export function formatDateOnlyIso(date: Date = new Date()): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

export function addDaysDateIso(days: number, baseDate: Date = new Date()): string {
  const next = new Date(baseDate.getFullYear(), baseDate.getMonth(), baseDate.getDate() + days);
  return formatDateOnlyIso(next);
}

export function isValidDateOnlyIso(raw: string): boolean {
  const trimmed = raw.trim();
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(trimmed);
  if (!match) {
    return false;
  }
  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  if (month < 1 || month > 12 || day < 1 || day > 31) {
    return false;
  }
  const parsed = new Date(year, month - 1, day);
  return (
    !Number.isNaN(parsed.getTime()) &&
    parsed.getFullYear() === year &&
    parsed.getMonth() === month - 1 &&
    parsed.getDate() === day
  );
}

export function dateOnlyToOpenedAtIso(raw: string): string | null {
  if (!isValidDateOnlyIso(raw)) {
    return null;
  }
  const [year, month, day] = raw.trim().split('-').map(Number);
  const parsed = new Date(year, month - 1, day, 12, 0, 0);
  if (Number.isNaN(parsed.getTime())) {
    return null;
  }
  return parsed.toISOString();
}

export function formatPackageVariantLabel(pkg?: BarcodePackageVariant | null): string {
  if (!pkg) {
    return 'brak danych';
  }
  if (typeof pkg.label === 'string' && pkg.label.trim() !== '') {
    return pkg.label.trim();
  }
  return `${formatNumberPl(pkg.package_amount, 2)} ${displayOrMissing(pkg.unit)}`;
}

export function formatDosageSummary(dosage?: SupplyDosage | null): string {
  if (!dosage || !dosage.verified) {
    return 'brak danych';
  }
  const parts: string[] = [`${formatNumberPl(dosage.dose_amount, 2)} ${dosage.unit}`];
  if (typeof dosage.dose_per_liters === 'number' && dosage.dose_per_liters > 0) {
    parts.push(`na ${formatNumberPl(dosage.dose_per_liters, 2)} l`);
  }
  let text = parts.join(' ');
  if (typeof dosage.interval_days === 'number' && dosage.interval_days > 0) {
    text = `${text}, co ${formatDaysRemainingPl(dosage.interval_days)}`;
  }
  return text;
}

export function mapSupplyEvidenceToEvidenceItem(evidence: SupplyEvidence): EvidenceItem {
  const source =
    evidence.source_ref && evidence.source_ref.trim() !== ''
      ? `${evidence.source_label} (${evidence.source_ref.trim()})`
      : evidence.source_label;

  return {
    column: evidence.source_label,
    value: evidence.quote,
    record_id: evidence.record_id,
    batch: evidence.batch,
    source,
    text: evidence.text,
  };
}

export function canRecordSupplyUse(supply: SupplyItem): boolean {
  return supply.dosage !== null && supply.dosage.verified && !supply.forecast.needs_tank_volume;
}

export type DeliveryOfferView = {
  offerId: number;
  shopName: string;
  locationCity: string | null;
  variant: string | null;
  priceLabel: string;
  deliveryLabel: string;
  totalLabel: string;
  offerUrl: string;
};

export function mapDeliveryOfferView(offer: DeliveryOfferItem): DeliveryOfferView {
  return {
    offerId: offer.offer_id,
    shopName: displayOrMissing(offer.shop_name),
    locationCity:
      offer.location_city && offer.location_city.trim() !== '' ? offer.location_city.trim() : null,
    variant: offer.variant && offer.variant.trim() !== '' ? offer.variant.trim() : null,
    priceLabel: formatPriceGroszePl(offer.price_grosze),
    deliveryLabel: displayOrMissing(offer.delivery_label),
    totalLabel: formatPriceGroszePl(offer.total_grosze),
    offerUrl: getOfferWebUrl(offer.offer_url),
  };
}

export type SupplyView = {
  readOnly: boolean;
  readOnlyMessage: string | null;
  id: number;
  tankId: number;
  tankName: string;
  catalogId: string;
  name: string;
  unitLabel: string;
  packageAmount: number;
  remainingAmount: number;
  remainingLabel: string;
  progressRatio: number;
  progressPercent: number;
  hasForecast: boolean;
  daysRemaining: number | null;
  daysRemainingLabel: string;
  dosePerUseLabel: string;
  intervalLabel: string;
  missingDataReason: string | null;
  needsTankVolume: boolean;
  lowStock: boolean;
  openedAtLabel: string;
  manualReminderOn: string | null;
  manualReminderLabel: string;
  canRecordUse: boolean;
  dosageSummary: string;
  dosageEvidence: EvidenceItem[];
  reorderOffers: DeliveryOfferView[];
};

export function mapSupplyView(supply: SupplyItem): SupplyView {
  const unitLabel = displayOrMissing(supply.unit_label || supply.unit);
  const remainingAmount =
    typeof supply.forecast?.remaining_amount === 'number' &&
    Number.isFinite(supply.forecast.remaining_amount)
      ? Math.max(0, supply.forecast.remaining_amount)
      : Math.max(0, supply.remaining_amount);
  const packageAmount =
    typeof supply.package_amount === 'number' && Number.isFinite(supply.package_amount)
      ? supply.package_amount
      : 0;
  const progressRatio =
    packageAmount > 0 ? Math.max(0, Math.min(1, remainingAmount / packageAmount)) : 0;
  const hasForecast =
    Boolean(supply.forecast?.has_forecast) &&
    typeof supply.forecast?.days_remaining === 'number' &&
    Number.isFinite(supply.forecast.days_remaining);

  return {
    readOnly: supply.read_only === true,
    readOnlyMessage: supply.read_only ? (supply.read_only_message ?? null) : null,
    id: supply.id,
    tankId: supply.tank_id,
    tankName: displayOrMissing(supply.tank_name),
    catalogId: supply.catalog_id,
    name: displayOrMissing(supply.name),
    unitLabel,
    packageAmount,
    remainingAmount,
    remainingLabel: `${formatNumberPl(remainingAmount, 2)} / ${formatNumberPl(packageAmount, 2)} ${unitLabel}`,
    progressRatio,
    progressPercent: Math.round(progressRatio * 100),
    hasForecast,
    daysRemaining: hasForecast ? supply.forecast.days_remaining : null,
    daysRemainingLabel: hasForecast
      ? formatDaysRemainingPl(supply.forecast.days_remaining)
      : 'brak danych',
    dosePerUseLabel:
      typeof supply.forecast?.dose_per_use === 'number' &&
      Number.isFinite(supply.forecast.dose_per_use)
        ? `${formatNumberPl(supply.forecast.dose_per_use, 2)} ${unitLabel}`
        : 'brak danych',
    intervalLabel:
      typeof supply.interval_days === 'number' && supply.interval_days > 0
        ? `co ${formatDaysRemainingPl(supply.interval_days)}`
        : 'brak danych',
    missingDataReason:
      typeof supply.forecast?.missing_data_reason === 'string' &&
      supply.forecast.missing_data_reason.trim() !== ''
        ? supply.forecast.missing_data_reason.trim()
        : null,
    needsTankVolume: Boolean(supply.forecast?.needs_tank_volume),
    lowStock: Boolean(supply.forecast?.low_stock),
    openedAtLabel: formatDateOnlyPl(supply.opened_at),
    manualReminderOn:
      typeof supply.manual_reminder_on === 'string' && supply.manual_reminder_on.trim() !== ''
        ? supply.manual_reminder_on.trim()
        : null,
    manualReminderLabel: formatDateOnlyPl(supply.manual_reminder_on),
    canRecordUse: canRecordSupplyUse(supply),
    dosageSummary: formatDosageSummary(supply.dosage),
    dosageEvidence: supply.dosage?.evidence
      ? [mapSupplyEvidenceToEvidenceItem(supply.dosage.evidence)]
      : [],
    reorderOffers: (supply.reorder_offers ?? []).map(mapDeliveryOfferView),
  };
}
