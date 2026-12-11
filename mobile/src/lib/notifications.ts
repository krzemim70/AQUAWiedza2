import type {
  NotificationPreferencesData,
  UpdateNotificationPreferencesPayload,
} from '@/lib/api';
import { displayOrMissing } from '@/lib/plan';

export type NotificationCategoryView = {
  code: string;
  label: string;
  email: boolean;
  push: boolean;
  transactional: boolean;
  decided: boolean;
  requiresMarketingConsent: boolean;
  marketingConsentGranted: boolean;
};

export type NotificationPreferencesView = {
  categories: NotificationCategoryView[];
  quietHoursEnabled: boolean;
  quietHoursStart: string;
  quietHoursEnd: string;
  timezone: string;
  dailyLimit: number;
  maxDailyLimit: number;
  defaultDailyLimit: number;
};

export function isValidTimeHHMM(raw: string): boolean {
  return /^([01][0-9]|2[0-3]):([0-5][0-9])$/.test(raw.trim());
}

export function mapNotificationPreferencesView(
  data: NotificationPreferencesData
): NotificationPreferencesView {
  const categories: NotificationCategoryView[] = Object.entries(data.categories ?? {}).map(
    ([code, item]) => ({
      code,
      label: displayOrMissing(item.label || code),
      email: Boolean(item.email),
      push: Boolean(item.push),
      transactional: Boolean(item.transactional),
      decided: Boolean(item.decided),
      requiresMarketingConsent: Boolean(item.requires_marketing_consent),
      marketingConsentGranted: Boolean(item.marketing_consent_granted),
    })
  );

  return {
    categories,
    quietHoursEnabled: Boolean(data.quiet_hours?.enabled),
    quietHoursStart: displayOrMissing(data.quiet_hours?.start),
    quietHoursEnd: displayOrMissing(data.quiet_hours?.end),
    timezone: displayOrMissing(data.quiet_hours?.timezone),
    dailyLimit:
      typeof data.daily_limit?.limit === 'number' && Number.isFinite(data.daily_limit.limit)
        ? data.daily_limit.limit
        : 0,
    maxDailyLimit:
      typeof data.daily_limit?.max_limit === 'number' &&
      Number.isFinite(data.daily_limit.max_limit)
        ? data.daily_limit.max_limit
        : 0,
    defaultDailyLimit:
      typeof data.daily_limit?.default_limit === 'number' &&
      Number.isFinite(data.daily_limit.default_limit)
        ? data.daily_limit.default_limit
        : 0,
  };
}

export type ValidateDailyLimitResult =
  | { ok: true; value: number | null }
  | { ok: false; error: string };

export function validateDailyLimitInput(
  raw: string,
  maxLimit: number
): ValidateDailyLimitResult {
  const trimmed = raw.trim();
  if (trimmed === '') {
    return { ok: true, value: null };
  }
  if (!/^\d+$/.test(trimmed)) {
    return { ok: false, error: 'Dzienny limit musi być liczbą całkowitą.' };
  }
  const value = Number.parseInt(trimmed, 10);
  if (!Number.isFinite(value) || value < 0 || value > maxLimit) {
    return {
      ok: false,
      error: `Dzienny limit powiadomień musi mieścić się w przedziale od 0 do ${maxLimit}.`,
    };
  }
  return { ok: true, value };
}

export function buildNotificationPreferencesPatch(input: {
  categories: readonly NotificationCategoryView[];
  quietHoursEnabled: boolean;
  quietHoursStart: string;
  quietHoursEnd: string;
  dailyLimit: number | null;
}): UpdateNotificationPreferencesPayload {
  const categories: Record<string, { email?: boolean; push?: boolean }> = {};
  for (const item of input.categories) {
    if (item.transactional) {
      categories[item.code] = { push: item.push };
    } else {
      categories[item.code] = { email: item.email, push: item.push };
    }
  }

  return {
    categories,
    quiet_hours: {
      enabled: input.quietHoursEnabled,
      start: input.quietHoursStart.trim(),
      end: input.quietHoursEnd.trim(),
    },
    daily_limit: input.dailyLimit,
  };
}
