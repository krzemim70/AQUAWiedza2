export type PlanLabel = 'Free' | 'Pro' | 'brak danych';

export function mapPlanLabel(tier?: string | null, plan?: string | null): PlanLabel {
  const candidate =
    typeof tier === 'string' && tier.trim() !== ''
      ? tier.trim().toLowerCase()
      : typeof plan === 'string' && plan.trim() !== ''
        ? plan.trim().toLowerCase()
        : '';

  if (candidate === 'tank' || candidate === 'free') {
    return 'Free';
  }
  if (candidate === 'fishroom' || candidate === 'pro') {
    return 'Pro';
  }

  return 'brak danych';
}

export function displayOrMissing(value?: string | null): string {
  if (typeof value !== 'string') {
    return 'brak danych';
  }
  const trimmed = value.trim();
  return trimmed !== '' ? trimmed : 'brak danych';
}

export function formatDateTimePl(iso?: string | null): string {
  if (typeof iso !== 'string' || iso.trim() === '') {
    return 'brak danych';
  }
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) {
    return 'brak danych';
  }

  const day = String(date.getDate()).padStart(2, '0');
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const year = date.getFullYear();
  const hours = String(date.getHours()).padStart(2, '0');
  const minutes = String(date.getMinutes()).padStart(2, '0');

  return `${day}.${month}.${year}, ${hours}:${minutes}`;
}
