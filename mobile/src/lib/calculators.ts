import type { CalculatorName, CalculatorResponseData } from '@/lib/api';
import { formatNumberPl } from '@/lib/aquarium';
import { displayOrMissing } from '@/lib/plan';

export type DosageUnitOption = 'ml' | 'g' | 'kropli' | 'tabletek' | 'miarek';

export const CALCULATOR_TABS: readonly { value: CalculatorName; label: string }[] = [
  { value: 'volume', label: 'Objętość' },
  { value: 'stocking', label: 'Obsada' },
  { value: 'dosage', label: 'Dawkowanie' },
  { value: 'co2', label: 'CO2' },
  { value: 'redfield', label: 'Redfield' },
] as const;

export const VOLUME_SHAPE_OPTIONS: readonly { value: 'cuboid' | 'cylinder'; label: string }[] = [
  { value: 'cuboid', label: 'Prostopadłościan' },
  { value: 'cylinder', label: 'Walec' },
] as const;

export const DOSAGE_UNIT_OPTIONS: readonly { value: DosageUnitOption; label: string }[] = [
  { value: 'ml', label: 'ml' },
  { value: 'g', label: 'g' },
  { value: 'kropli', label: 'kropli' },
  { value: 'tabletek', label: 'tabletek' },
  { value: 'miarek', label: 'miarek' },
] as const;

export type CalculatorExtraRow = {
  label: string;
  value: string;
};

export type CalculatorResultView = {
  calculator: string;
  formulaName: string;
  isMissingData: boolean;
  formattedValue: string;
  steps: string[];
  notes: string[];
  extraRows: CalculatorExtraRow[];
};

export function mapCalculatorResultView(data: CalculatorResponseData): CalculatorResultView {
  const hasNumericValue = typeof data.value === 'number' && Number.isFinite(data.value);
  const isMissingData = !hasNumericValue || data.status === 'brak danych';
  const unit = typeof data.unit === 'string' ? data.unit.trim() : '';

  const formattedValue = isMissingData
    ? 'brak danych'
    : unit !== ''
      ? `${formatNumberPl(data.value, 2)} ${unit}`
      : formatNumberPl(data.value, 2);

  const extraRows: CalculatorExtraRow[] = [];
  const details = data.details ?? {};

  if (data.calculator === 'volume') {
    if (typeof details.net === 'number' && Number.isFinite(details.net)) {
      extraRows.push({
        label: 'Po odjęciu',
        value: `${formatNumberPl(details.net, 2)} l`,
      });
    }
    if (typeof details.band_label === 'string' && details.band_label.trim() !== '') {
      extraRows.push({
        label: 'Pasmo wielkości',
        value: details.band_label.trim(),
      });
    }
  }

  if (data.calculator === 'stocking') {
    if (typeof details.total_cm === 'number' && Number.isFinite(details.total_cm)) {
      extraRows.push({
        label: 'Suma długości ryb',
        value: `${formatNumberPl(details.total_cm, 2)} cm`,
      });
    }
  }

  if (data.calculator === 'redfield') {
    if (typeof data.mass_ratio === 'number' && Number.isFinite(data.mass_ratio)) {
      extraRows.push({
        label: 'Stosunek masowy NO3:PO4',
        value: formatNumberPl(data.mass_ratio, 2),
      });
    }
    if (typeof data.zone_label === 'string' && data.zone_label.trim() !== '') {
      extraRows.push({
        label: 'Strefa',
        value: data.zone_label.trim(),
      });
    }
    if (typeof data.message === 'string' && data.message.trim() !== '') {
      extraRows.push({
        label: 'Opis strefy',
        value: data.message.trim(),
      });
    }
  }

  return {
    calculator: data.calculator,
    formulaName: displayOrMissing(data.formula_name),
    isMissingData,
    formattedValue,
    steps: Array.isArray(data.steps)
      ? data.steps.filter((s): s is string => typeof s === 'string' && s.trim() !== '')
      : [],
    notes: Array.isArray(data.notes)
      ? data.notes.filter((n): n is string => typeof n === 'string' && n.trim() !== '')
      : [],
    extraRows,
  };
}
