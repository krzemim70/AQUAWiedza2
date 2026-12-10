import { formatDateTimePl, mapPlanLabel } from '@/lib/plan';

export type ProTrialState = {
  can_start: boolean;
  can_cancel: boolean;
  active: boolean;
  used: boolean;
  trial_days: number;
  started_at: string | null;
  ends_at: string | null;
  cancelled_at: string | null;
};

export type AccountLevel = {
  kind: 'free' | 'pro' | 'trial' | 'unknown';
  label: string;
  detail: string | null;
  canStartTrial: boolean;
  canCancelTrial: boolean;
  trialDays: number | null;
};

type UserLike = {
  tier?: string | null;
  plan?: string | null;
  fishroom_ends_at?: string | null;
  trial?: ProTrialState | null;
};

export function mapAccountLevel(user: UserLike | null | undefined): AccountLevel {
  const trial = user?.trial ?? null;
  const base = {
    canStartTrial: trial?.can_start === true,
    canCancelTrial: trial?.can_cancel === true,
    trialDays: typeof trial?.trial_days === 'number' ? trial.trial_days : null,
  };

  if (trial?.active) {
    const end = trial.ends_at ?? user?.fishroom_ends_at ?? null;
    return {
      ...base,
      kind: 'trial',
      label: 'Pro (okres próbny)',
      detail: end ? `Okres próbny trwa do ${formatDateTimePl(end)}.` : 'Okres próbny jest aktywny.',
    };
  }

  const label = mapPlanLabel(user?.tier, user?.plan);
  if (label === 'Pro') {
    const end = user?.fishroom_ends_at ?? null;
    return {
      ...base,
      kind: 'pro',
      label: 'Pro',
      detail: end ? `Pro aktywne do ${formatDateTimePl(end)}.` : null,
    };
  }
  if (label === 'Free') {
    return {
      ...base,
      kind: 'free',
      label: 'Free',
      detail: trial?.used
        ? 'Okres próbny Pro został już wykorzystany. Dane zostają, pozycje ponad limit Free są tylko do odczytu.'
        : null,
    };
  }
  return { ...base, kind: 'unknown', label: 'brak danych', detail: null };
}

/** Kody błędów API v1 oznaczające limit Free lub tryb tylko do odczytu. */
const LIMIT_CODES = new Set([
  'tank_limit',
  'reminder_limit',
  'plan_limit',
  'supply_limit',
  'assistant_daily_limit',
  'fishroom_required',
  'tank_read_only',
  'reminder_read_only',
  'supply_read_only',
]);

export function isLimitErrorCode(code: string | null | undefined): boolean {
  return typeof code === 'string' && LIMIT_CODES.has(code);
}

export type LimitNotice = {
  code: string;
  message: string;
  readOnly: boolean;
};

/** Zwraca komunikat do wspólnego okna albo null, gdy błąd nie dotyczy limitów. */
export function mapLimitError(
  status: number,
  code: string,
  message: string
): LimitNotice | null {
  if (status !== 403 || !isLimitErrorCode(code)) {
    return null;
  }
  const text = message.trim() !== '' ? message.trim() : 'Ta funkcja ma limit na koncie Free.';
  return { code, message: text, readOnly: code.endsWith('_read_only') };
}

/** Tabela z docs/02-projekt/31-plan-startu.md, sekcja 2 (kolumna Pro). */
export const PRO_BENEFITS: readonly string[] = [
  'Akwaria bez limitu',
  'Pełna historia pomiarów i trendy',
  'Przypomnienia bez limitu i sugestie z pomiarów',
  'Zapasy bez limitu i propozycje zamówień',
  'Asystent bez limitu pytań',
];

export function trialButtonLabel(days: number | null): string {
  return days ? `Wypróbuj Pro na ${days} dni` : 'Wypróbuj Pro';
}
