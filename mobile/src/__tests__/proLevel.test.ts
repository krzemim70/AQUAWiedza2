import { isLimitErrorCode, mapAccountLevel, mapLimitError, trialButtonLabel } from '@/lib/proLevel';
import { mapTankSummaryView } from '@/lib/aquarium';

const trial = (over = {}) => ({
  can_start: false,
  can_cancel: false,
  active: false,
  used: false,
  trial_days: 14,
  started_at: null,
  ends_at: null,
  cancelled_at: null,
  ...over,
});

describe('poziom konta i okres próbny', () => {
  it('Free z dostępnym okresem próbnym', () => {
    const l = mapAccountLevel({ tier: 'tank', trial: trial({ can_start: true }) });
    expect(l.kind).toBe('free');
    expect(l.label).toBe('Free');
    expect(l.canStartTrial).toBe(true);
    expect(l.canCancelTrial).toBe(false);
    expect(trialButtonLabel(l.trialDays)).toBe('Wypróbuj Pro na 14 dni');
  });

  it('okres próbny aktywny pokazuje datę końca i rezygnację', () => {
    const l = mapAccountLevel({
      tier: 'fishroom',
      trial: trial({ active: true, can_cancel: true, ends_at: '2026-12-24T12:00:00Z' }),
    });
    expect(l.kind).toBe('trial');
    expect(l.label).toBe('Pro (okres próbny)');
    expect(l.detail).toContain('2026');
    expect(l.canCancelTrial).toBe(true);
    expect(l.canStartTrial).toBe(false);
  });

  it('Pro płatne bez przycisków okresu próbnego', () => {
    const l = mapAccountLevel({ tier: 'fishroom', trial: trial({ used: true }) });
    expect(l.kind).toBe('pro');
    expect(l.canStartTrial).toBe(false);
  });

  it('Free po wykorzystanym okresie próbnym nie oferuje startu', () => {
    const l = mapAccountLevel({ tier: 'tank', trial: trial({ used: true }) });
    expect(l.kind).toBe('free');
    expect(l.canStartTrial).toBe(false);
    expect(l.detail).toContain('wykorzystany');
  });

  it('brak danych użytkownika', () => {
    expect(mapAccountLevel(null).kind).toBe('unknown');
    expect(trialButtonLabel(null)).toBe('Wypróbuj Pro');
  });
});

describe('błędy limitów Free', () => {
  it('rozpoznaje kody limitów i tylko do odczytu', () => {
    for (const c of ['tank_limit', 'reminder_limit', 'plan_limit', 'assistant_daily_limit', 'tank_read_only']) {
      expect(isLimitErrorCode(c)).toBe(true);
    }
    expect(isLimitErrorCode('validation_failed')).toBe(false);
  });

  it('zwraca komunikat API i flagę odczytu', () => {
    expect(mapLimitError(403, 'tank_limit', ' Limit 1 zbiornik. ')).toEqual({
      code: 'tank_limit',
      message: 'Limit 1 zbiornik.',
      readOnly: false,
    });
    expect(mapLimitError(403, 'supply_read_only', 'x')?.readOnly).toBe(true);
    expect(mapLimitError(422, 'tank_limit', 'x')).toBeNull();
    expect(mapLimitError(403, 'forbidden', 'x')).toBeNull();
  });
});

describe('flagi tylko do odczytu', () => {
  it('mapuje read_only zbiornika', () => {
    const base = { id: 1, name: 'A', type: 'x', volume_liters: 10, size_band: null, size_band_label: null, latest_measurement: null };
    expect(mapTankSummaryView({ ...base, read_only: true, read_only_message: 'Tylko odczyt' }).readOnly).toBe(true);
    expect(mapTankSummaryView(base).readOnly).toBe(false);
  });
});
