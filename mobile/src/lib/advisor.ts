import type {
  AdvisorCheckReport,
  AdvisorCheckRowItem,
  AdvisorFindingItem,
  EvidenceItem,
  TankSizeBand,
} from '@/lib/api';
import { displayOrMissing } from '@/lib/plan';

export const ADVISOR_SIZE_BAND_OPTIONS: readonly { value: TankSizeBand; label: string }[] = [
  { value: 'nano', label: 'Nano (< 40 l)' },
  { value: 'small', label: 'Małe (40-100 l)' },
  { value: 'medium', label: 'Średnie (101-250 l)' },
  { value: 'large', label: 'Duże (251-500 l)' },
  { value: 'huge', label: 'Bardzo duże (> 500 l)' },
] as const;

export const ADVISOR_TEMP_BAND_OPTIONS: readonly {
  value: 'cold' | 'temperate' | 'warm';
  label: string;
}[] = [
  { value: 'cold', label: 'Zimna (18-21,5 °C)' },
  { value: 'temperate', label: 'Umiarkowana (22-25,5 °C)' },
  { value: 'warm', label: 'Ciepła (26-30 °C)' },
] as const;

export const ADVISOR_PH_BAND_OPTIONS: readonly {
  value: 'acidic' | 'neutral' | 'alkaline';
  label: string;
}[] = [
  { value: 'acidic', label: 'Kwaśna (< 6,8)' },
  { value: 'neutral', label: 'Obojętna (6,8-7,4)' },
  { value: 'alkaline', label: 'Zasadowa (> 7,4)' },
] as const;

const CHECK_LABELS: Record<string, string> = {
  tank_too_small: 'Pasmo wielkości zbiornika',
  tank_type: 'Typ zbiornika',
  temperature_pair: 'Temperatura (pary gatunków)',
  temperature_tank: 'Temperatura wobec ustawień zbiornika',
  ph_pair: 'pH (pary gatunków)',
  ph_tank: 'pH wobec ustawień zbiornika',
  temperament: 'Etykiety temperamentu',
  co2_missing: 'CO2 roślin a sprzęt zbiornika',
};

export type AdvisorTone = 'danger' | 'warning' | 'info' | 'success';

export type AdvisorFindingView = {
  key: string;
  check: string;
  checkLabel: string;
  severity: string;
  severityLabel: string;
  tone: AdvisorTone;
  ids: string[];
  text: string;
  evidence: EvidenceItem[];
};

export type AdvisorCheckRowView = {
  check: string;
  label: string;
  checked: number;
  noData: number;
};

export type AdvisorReportView = {
  assessed: boolean;
  verdict: string;
  verdictLabel: string;
  verdictTone: AdvisorTone;
  unknownCount: number;
  counts: {
    conflict: number;
    warning: number;
    info: number;
  };
  findings: AdvisorFindingView[];
  rows: AdvisorCheckRowView[];
};

export function mapAdvisorCheckLabel(check?: string | null): string {
  if (typeof check !== 'string' || check.trim() === '') {
    return 'brak danych';
  }
  const key = check.trim().toLowerCase();
  return CHECK_LABELS[key] ?? check.trim();
}

export function mapAdvisorSeverityLabel(severity?: string | null): string {
  if (severity === 'conflict') {
    return 'Konflikt';
  }
  if (severity === 'warning') {
    return 'Ostrzeżenie';
  }
  if (severity === 'info') {
    return 'Informacja';
  }
  return 'brak danych';
}

export function mapAdvisorSeverityTone(severity?: string | null): AdvisorTone {
  if (severity === 'conflict') {
    return 'danger';
  }
  if (severity === 'warning') {
    return 'warning';
  }
  return 'info';
}

function resolveVerdictTone(report: AdvisorCheckReport): AdvisorTone {
  if (!report.assessed) {
    return 'info';
  }
  if ((report.counts?.conflict ?? 0) > 0) {
    return 'danger';
  }
  if ((report.counts?.warning ?? 0) > 0 || report.verdict === 'notes') {
    return 'warning';
  }
  if (report.verdict === 'ok' || report.findings.length === 0) {
    return 'success';
  }
  return 'info';
}

function mapFinding(item: AdvisorFindingItem): AdvisorFindingView {
  return {
    key: item.key,
    check: item.check,
    checkLabel: mapAdvisorCheckLabel(item.check),
    severity: item.severity,
    severityLabel: mapAdvisorSeverityLabel(item.severity),
    tone: mapAdvisorSeverityTone(item.severity),
    ids: Array.isArray(item.ids) ? item.ids : [],
    text: displayOrMissing(item.text),
    evidence: Array.isArray(item.evidence) ? item.evidence : [],
  };
}

function mapCheckRow(row: AdvisorCheckRowItem): AdvisorCheckRowView {
  return {
    check: row.check,
    label: mapAdvisorCheckLabel(row.check),
    checked: typeof row.checked === 'number' && Number.isFinite(row.checked) ? row.checked : 0,
    noData: typeof row.no_data === 'number' && Number.isFinite(row.no_data) ? row.no_data : 0,
  };
}

export function mapAdvisorReportView(report: AdvisorCheckReport): AdvisorReportView {
  const counts = {
    conflict: report.counts?.conflict ?? 0,
    warning: report.counts?.warning ?? 0,
    info: report.counts?.info ?? 0,
  };

  return {
    assessed: Boolean(report.assessed),
    verdict: displayOrMissing(report.verdict),
    verdictLabel: displayOrMissing(report.verdict_label),
    verdictTone: resolveVerdictTone(report),
    unknownCount:
      typeof report.unknown_count === 'number' && Number.isFinite(report.unknown_count)
        ? report.unknown_count
        : 0,
    counts,
    findings: Array.isArray(report.findings) ? report.findings.map(mapFinding) : [],
    rows: Array.isArray(report.rows) ? report.rows.map(mapCheckRow) : [],
  };
}
