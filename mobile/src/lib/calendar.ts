import type {
  EvidenceItem,
  JournalEntryItem,
  JournalListMeta,
  ReminderOccurrenceItem,
  ReminderSuggestionItem,
  ReminderTypeValue,
} from '@/lib/api';
import { displayOrMissing, formatDateTimePl } from '@/lib/plan';
import {
  formatDateOnlyIso,
  formatDateOnlyPl,
  formatDaysRemainingPl,
  isValidDateOnlyIso,
} from '@/lib/supplies';

export type ReminderTypeOption = {
  value: ReminderTypeValue;
  label: string;
};

export const REMINDER_TYPE_OPTIONS: readonly ReminderTypeOption[] = [
  { value: 'water_change', label: 'Podmiana wody' },
  { value: 'water_test', label: 'Test wody' },
  { value: 'filter_cleaning', label: 'Czyszczenie filtra' },
  { value: 'fertilization', label: 'Nawożenie' },
  { value: 'other', label: 'Inne' },
] as const;

const REMINDER_TYPE_LABELS: Record<string, string> = {
  water_change: 'Podmiana wody',
  filter_cleaning: 'Czyszczenie filtra',
  fertilization: 'Nawożenie',
  water_test: 'Test wody',
  other: 'Inne',
};

export const MONTH_NAMES_PL: readonly string[] = [
  'Styczeń',
  'Luty',
  'Marzec',
  'Kwiecień',
  'Maj',
  'Czerwiec',
  'Lipiec',
  'Sierpień',
  'Wrzesień',
  'Październik',
  'Listopad',
  'Grudzień',
] as const;

export const WEEKDAY_SHORT_PL: readonly string[] = [
  'Pn',
  'Wt',
  'Śr',
  'Cz',
  'Pt',
  'Sb',
  'Nd',
] as const;

export type MonthKey = {
  year: number;
  month: number; // 1..12
};

export function mapReminderTypeLabel(type?: string | null): string {
  if (typeof type !== 'string' || type.trim() === '') {
    return 'brak danych';
  }
  const key = type.trim();
  return REMINDER_TYPE_LABELS[key] ?? key;
}

export function getCurrentMonthKey(now: Date = new Date()): MonthKey {
  return {
    year: now.getFullYear(),
    month: now.getMonth() + 1,
  };
}

export function shiftMonth(key: MonthKey, deltaMonths: number): MonthKey {
  const shifted = new Date(key.year, key.month - 1 + deltaMonths, 1);
  return {
    year: shifted.getFullYear(),
    month: shifted.getMonth() + 1,
  };
}

export function getMonthDateRange(key: MonthKey): { from: string; to: string } {
  const firstDay = new Date(key.year, key.month - 1, 1);
  const lastDay = new Date(key.year, key.month, 0);
  return {
    from: formatDateOnlyIso(firstDay),
    to: formatDateOnlyIso(lastDay),
  };
}

export function formatMonthTitlePl(key: MonthKey): string {
  const monthName = MONTH_NAMES_PL[key.month - 1] ?? 'brak danych';
  return `${monthName} ${key.year}`;
}

export type CalendarDayCell = {
  dateIso: string;
  dayNumber: number;
  inCurrentMonth: boolean;
  isToday: boolean;
  pendingCount: number;
  doneCount: number;
  overdueCount: number;
  totalCount: number;
};

export function buildMonthCalendarGrid(
  key: MonthKey,
  occurrences: readonly ReminderOccurrenceItem[],
  todayIso: string
): CalendarDayCell[][] {
  const countsByDate: Record<
    string,
    { pending: number; done: number; overdue: number; total: number }
  > = {};

  for (const occ of occurrences) {
    const dateKey = typeof occ.due_on === 'string' ? occ.due_on.trim() : '';
    if (!dateKey) {
      continue;
    }
    const bucket = countsByDate[dateKey] ?? { pending: 0, done: 0, overdue: 0, total: 0 };
    bucket.total += 1;
    if (occ.state === 'done') {
      bucket.done += 1;
    } else {
      bucket.pending += 1;
      if (dateKey < todayIso) {
        bucket.overdue += 1;
      }
    }
    countsByDate[dateKey] = bucket;
  }

  const firstOfMonth = new Date(key.year, key.month - 1, 1);
  const lastOfMonth = new Date(key.year, key.month, 0);
  const leadingDays = (firstOfMonth.getDay() + 6) % 7; // Poniedziałek = 0
  const daysInMonth = lastOfMonth.getDate();
  const totalCells = Math.ceil((leadingDays + daysInMonth) / 7) * 7;

  const startDate = new Date(key.year, key.month - 1, 1 - leadingDays);
  const weeks: CalendarDayCell[][] = [];

  for (let offset = 0; offset < totalCells; offset += 7) {
    const row: CalendarDayCell[] = [];
    for (let col = 0; col < 7; col += 1) {
      const cellDate = new Date(
        startDate.getFullYear(),
        startDate.getMonth(),
        startDate.getDate() + offset + col
      );
      const dateIso = formatDateOnlyIso(cellDate);
      const counts = countsByDate[dateIso] ?? { pending: 0, done: 0, overdue: 0, total: 0 };
      row.push({
        dateIso,
        dayNumber: cellDate.getDate(),
        inCurrentMonth:
          cellDate.getFullYear() === key.year && cellDate.getMonth() + 1 === key.month,
        isToday: dateIso === todayIso,
        pendingCount: counts.pending,
        doneCount: counts.done,
        overdueCount: counts.overdue,
        totalCount: counts.total,
      });
    }
    weeks.push(row);
  }

  return weeks;
}

export function filterOccurrencesForDay(
  occurrences: readonly ReminderOccurrenceItem[],
  selectedDateIso: string | null
): ReminderOccurrenceItem[] {
  if (!selectedDateIso) {
    return [...occurrences];
  }
  return occurrences.filter((occ) => occ.due_on === selectedDateIso);
}

export type ReminderOccurrenceView = {
  id: number;
  reminderId: number;
  tankId: number;
  tankName: string;
  type: string;
  typeLabel: string;
  label: string | null;
  title: string;
  dueOn: string;
  dueOnLabel: string;
  intervalDays: number | null;
  intervalLabel: string;
  state: string;
  isDone: boolean;
  isOverdue: boolean;
  isToday: boolean;
  statusLabel: string;
  completedAtLabel: string;
  version: number;
  readOnly: boolean;
  readOnlyMessage: string | null;
};

export function mapReminderOccurrenceView(
  occ: ReminderOccurrenceItem,
  options: { tankName?: string | null; todayIso: string }
): ReminderOccurrenceView {
  const typeLabel = mapReminderTypeLabel(occ.type);
  const cleanLabel =
    typeof occ.label === 'string' && occ.label.trim() !== '' ? occ.label.trim() : null;
  const rawTitle =
    typeof occ.title === 'string' && occ.title.trim() !== ''
      ? occ.title.trim()
      : cleanLabel ?? (typeLabel !== 'brak danych' ? typeLabel : '');
  const isDone = occ.state === 'done';
  const dueOn = typeof occ.due_on === 'string' ? occ.due_on.trim() : '';
  const isOverdue = !isDone && dueOn !== '' && dueOn < options.todayIso;
  const isToday = !isDone && dueOn !== '' && dueOn === options.todayIso;

  let statusLabel = 'Zaplanowane';
  if (isDone) {
    statusLabel = 'Wykonane';
  } else if (isOverdue) {
    statusLabel = 'Zaległe';
  } else if (isToday) {
    statusLabel = 'Dzisiaj';
  }

  const intervalDays =
    typeof occ.interval_days === 'number' && Number.isFinite(occ.interval_days) && occ.interval_days > 0
      ? Math.round(occ.interval_days)
      : null;

  return {
    id: occ.id,
    reminderId: occ.reminder_id,
    tankId: occ.tank_id,
    tankName: displayOrMissing(options.tankName),
    type: occ.type,
    typeLabel,
    label: cleanLabel,
    title: displayOrMissing(rawTitle),
    dueOn,
    dueOnLabel: formatDateOnlyPl(dueOn),
    intervalDays,
    intervalLabel: intervalDays !== null ? `Co ${formatDaysRemainingPl(intervalDays)}` : 'Jednorazowe',
    state: occ.state,
    isDone,
    isOverdue,
    isToday,
    statusLabel,
    completedAtLabel: formatDateTimePl(occ.completed_at),
    version: occ.version,
    readOnly: occ.read_only === true,
    readOnlyMessage:
      occ.read_only && typeof occ.read_only_message === 'string' && occ.read_only_message.trim() !== ''
        ? occ.read_only_message.trim()
        : null,
  };
}

export type ReminderSuggestionSourceView = {
  name: string;
  evidence: EvidenceItem;
};

export type ReminderSuggestionView = {
  type: string;
  label: string;
  sources: ReminderSuggestionSourceView[];
  allEvidence: EvidenceItem[];
};

export function mapReminderSuggestionView(item: ReminderSuggestionItem): ReminderSuggestionView {
  const sources = (item.sources ?? []).map((src) => ({
    name: displayOrMissing(src.name),
    evidence: src.evidence,
  }));
  const fallbackLabel = mapReminderTypeLabel(item.type);
  const label =
    typeof item.label === 'string' && item.label.trim() !== ''
      ? item.label.trim()
      : fallbackLabel;

  return {
    type: item.type,
    label,
    sources,
    allEvidence: sources.map((src) => src.evidence),
  };
}

export type ReminderFormValidationResult =
  | {
      ok: true;
      value: {
        tank_id: number;
        type: ReminderTypeValue;
        label: string | null;
        due_on: string;
        interval_days: number | null;
      };
    }
  | {
      ok: false;
      errors: Partial<Record<'tank_id' | 'type' | 'label' | 'due_on' | 'interval_days', string>>;
    };

const VALID_REMINDER_TYPES = new Set<string>(REMINDER_TYPE_OPTIONS.map((opt) => opt.value));

export function validateReminderFormInput(input: {
  tankId: number | null;
  type: string;
  label: string;
  dueOn: string;
  intervalDays: string;
}): ReminderFormValidationResult {
  const errors: Partial<Record<'tank_id' | 'type' | 'label' | 'due_on' | 'interval_days', string>> =
    {};

  if (typeof input.tankId !== 'number' || !Number.isInteger(input.tankId) || input.tankId <= 0) {
    errors.tank_id = 'Wybierz zbiornik.';
  }

  const trimmedType = input.type.trim();
  if (!VALID_REMINDER_TYPES.has(trimmedType)) {
    errors.type = 'Wybierz rodzaj przypomnienia.';
  }

  const trimmedLabel = input.label.trim();
  if (trimmedLabel.length > 100) {
    errors.label = 'Nazwa przypomnienia może mieć maksymalnie 100 znaków.';
  }

  const trimmedDue = input.dueOn.trim();
  if (trimmedDue === '') {
    errors.due_on = 'Podaj termin w formacie RRRR-MM-DD.';
  } else if (!isValidDateOnlyIso(trimmedDue)) {
    errors.due_on = 'Podaj poprawną datę w formacie RRRR-MM-DD.';
  }

  const trimmedInterval = input.intervalDays.trim();
  let parsedInterval: number | null = null;
  if (trimmedInterval !== '') {
    if (!/^\d+$/.test(trimmedInterval)) {
      errors.interval_days = 'Powtarzanie musi być dodatnią liczbą dni.';
    } else {
      const value = Number.parseInt(trimmedInterval, 10);
      if (!Number.isFinite(value) || value <= 0) {
        errors.interval_days = 'Powtarzanie musi być większe od zera.';
      } else {
        parsedInterval = value;
      }
    }
  }

  if (Object.keys(errors).length > 0) {
    return { ok: false, errors };
  }

  return {
    ok: true,
    value: {
      tank_id: input.tankId!,
      type: trimmedType as ReminderTypeValue,
      label: trimmedLabel !== '' ? trimmedLabel : null,
      due_on: trimmedDue,
      interval_days: parsedInterval,
    },
  };
}

export type JournalEntryView = {
  id: number;
  tankId: number;
  entryDate: string;
  entryDateLabel: string;
  content: string;
  createdAtLabel: string;
};

export function mapJournalEntryView(entry: JournalEntryItem): JournalEntryView {
  return {
    id: entry.id,
    tankId: entry.tank_id,
    entryDate: entry.entry_date,
    entryDateLabel: formatDateOnlyPl(entry.entry_date),
    content: displayOrMissing(entry.content),
    createdAtLabel: formatDateTimePl(entry.created_at),
  };
}

export type JournalPaginationView = {
  currentPage: number;
  lastPage: number;
  perPage: number;
  total: number;
  hasPrevious: boolean;
  hasNext: boolean;
  readOnly: boolean;
  canAdd: boolean;
  readOnlyMessage: string | null;
};

export function mapJournalPaginationView(meta: JournalListMeta): JournalPaginationView {
  const currentPage = Math.max(1, meta.current_page || 1);
  const lastPage = Math.max(1, meta.last_page || 1);
  return {
    currentPage,
    lastPage,
    perPage: meta.per_page,
    total: Math.max(0, meta.total || 0),
    hasPrevious: currentPage > 1,
    hasNext: currentPage < lastPage,
    readOnly: meta.read_only === true,
    canAdd: meta.can_add === true,
    readOnlyMessage:
      typeof meta.read_only_message === 'string' && meta.read_only_message.trim() !== ''
        ? meta.read_only_message.trim()
        : null,
  };
}

export type JournalFormValidationResult =
  | { ok: true; value: { entry_date: string; content: string } }
  | { ok: false; errors: Partial<Record<'entry_date' | 'content', string>> };

export function validateJournalEntryInput(input: {
  entryDate: string;
  content: string;
}): JournalFormValidationResult {
  const errors: Partial<Record<'entry_date' | 'content', string>> = {};
  const trimmedDate = input.entryDate.trim();
  const trimmedContent = input.content.trim();

  if (trimmedDate === '') {
    errors.entry_date = 'Podaj datę wpisu w formacie RRRR-MM-DD.';
  } else if (!isValidDateOnlyIso(trimmedDate)) {
    errors.entry_date = 'Podaj poprawną datę w formacie RRRR-MM-DD.';
  }

  if (trimmedContent === '') {
    errors.content = 'Wpisz treść notatki.';
  } else if (trimmedContent.length > 5000) {
    errors.content = 'Treść wpisu może mieć maksymalnie 5000 znaków.';
  }

  if (Object.keys(errors).length > 0) {
    return { ok: false, errors };
  }

  return {
    ok: true,
    value: {
      entry_date: trimmedDate,
      content: trimmedContent,
    },
  };
}
