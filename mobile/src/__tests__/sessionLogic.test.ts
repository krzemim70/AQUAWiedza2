import type { BootstrapData, UserProfile } from '@/lib/api';
import {
  evaluateBootstrap,
  initialSessionState,
  resolveNavigationTarget,
  sessionReducer,
} from '@/state/sessionLogic';

const sampleBootstrap: BootstrapData = {
  enabled: true,
  min_app_version: '1.0.0',
  consents: {
    version: '2',
    required_documents: ['terms', 'privacy', 'adult'],
  },
  email_verification_required: true,
  password_min_length: 8,
  plans: {
    free: {
      tier: 'tank',
      label: 'Free',
      tank_limit: 1,
      plan_limit: 1,
      supplies_limit: 5,
    },
    pro: {
      tier: 'fishroom',
      label: 'Pro',
      tank_limit: null,
      plan_limit: null,
      supplies_limit: 50,
      price_grosze: 1900,
      currency: 'PLN',
      period: 'month',
    },
  },
};

const activeUser: UserProfile = {
  id: 1,
  name: 'Anna Nowak',
  email: 'anna@example.pl',
  city: null,
  tier: 'tank',
  plan: 'Free',
  fishroom_ends_at: null,
  email_verified_at: '2026-12-01T10:00:00Z',
  consents_current: true,
};

describe('logika stanu sesji', () => {
  it('ocenia stan bootstrap pod kątem wyłączonego API i minimalnej wersji', () => {
    expect(evaluateBootstrap({ enabled: false, min_app_version: '1.0.0' }, '1.0.0')).toBe(
      'blocked_disabled'
    );
    expect(evaluateBootstrap({ enabled: true, min_app_version: '1.2.0' }, '1.0.0')).toBe(
      'blocked_outdated'
    );
    expect(evaluateBootstrap({ enabled: true, min_app_version: '1.0.0' }, '1.0.0')).toBe('ready');
  });

  it('przełącza sesję w tryb gościa, zalogowany, wymóg zgód oraz czyszczenie po 401', () => {
    let state = sessionReducer(initialSessionState, {
      type: 'BOOTSTRAP_READY',
      bootstrap: sampleBootstrap,
    });
    state = sessionReducer(state, { type: 'SESSION_UNAUTHENTICATED' });
    expect(state.status).toBe('unauthenticated');

    state = sessionReducer(state, { type: 'ENTER_GUEST' });
    expect(state.status).toBe('guest');
    expect(state.user).toBeNull();

    state = sessionReducer(state, {
      type: 'AUTH_SUCCESS',
      user: { ...activeUser, consents_current: false },
    });
    expect(state.status).toBe('consents_required');
    expect(state.requiredConsentVersion).toBe('2');

    state = sessionReducer(state, {
      type: 'CONSENTS_ACCEPTED',
      user: activeUser,
    });
    expect(state.status).toBe('authenticated');
    expect(state.user?.name).toBe('Anna Nowak');
    expect(state.requiredConsentVersion).toBeNull();

    state = sessionReducer(state, {
      type: 'USER_UPDATED',
      user: { ...activeUser, name: 'Anna K.' },
    });
    expect(state.user?.name).toBe('Anna K.');

    state = sessionReducer(state, {
      type: 'CONSENTS_REQUIRED',
      requiredVersion: '3',
    });
    expect(state.status).toBe('consents_required');
    expect(state.requiredConsentVersion).toBe('3');

    state = sessionReducer(state, {
      type: 'SESSION_CLEARED',
      notice: 'Sesja wygasła. Zaloguj się ponownie.',
    });
    expect(state.status).toBe('unauthenticated');
    expect(state.user).toBeNull();
    expect(state.noticeMessage).toBe('Sesja wygasła. Zaloguj się ponownie.');
  });

  it('wyznacza poprawną trasę docelową dla każdego stanu sesji', () => {
    expect(resolveNavigationTarget('blocked_disabled', ['(tabs)', 'pulpit'])).toBeNull();
    expect(resolveNavigationTarget('blocked_outdated', ['(auth)', 'login'])).toBeNull();

    expect(resolveNavigationTarget('unauthenticated', ['(tabs)', 'pulpit'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['(auth)', 'login'])).toBeNull();
    expect(resolveNavigationTarget('unauthenticated', ['(auth)', 'register'])).toBeNull();
    expect(resolveNavigationTarget('unauthenticated', ['(auth)', 'consents'])).toBe(
      '/(auth)/login'
    );

    expect(resolveNavigationTarget('consents_required', ['(tabs)', 'pulpit'])).toBe(
      '/(auth)/consents'
    );
    expect(resolveNavigationTarget('consents_required', ['(auth)', 'consents'])).toBeNull();

    expect(resolveNavigationTarget('authenticated', ['(auth)', 'login'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('authenticated', ['(tabs)', 'konto'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['tank', '12'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['tank', '12', 'measure'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['scanner'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['catalog'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['catalog', 'fauna', 'FN0011'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['advisor'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['calculators'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['plans'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['plans', '5'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['cart'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['cart', 'accept-prices'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['orders'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['orders', '12'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['watches'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['calendar'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['notifications'])).toBeNull();
    expect(resolveNavigationTarget('authenticated', ['tank', '12', 'journal'])).toBeNull();

    expect(resolveNavigationTarget('guest', ['(tabs)', 'pulpit'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['scanner'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['catalog'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['catalog', 'fauna', 'FN0011'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['advisor'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['calculators'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['(auth)', 'register'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['(auth)', 'login'])).toBeNull();
    expect(resolveNavigationTarget('guest', ['(auth)', 'consents'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['tank', '12'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['plans'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['cart'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['orders'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['watches'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['calendar'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['notifications'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('guest', ['tank', '12', 'journal'])).toBe('/(tabs)/pulpit');
    expect(resolveNavigationTarget('unauthenticated', ['scanner'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['catalog'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['advisor'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['calculators'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['plans'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['cart'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['orders'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['watches'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['calendar'])).toBe('/(auth)/login');
    expect(resolveNavigationTarget('unauthenticated', ['notifications'])).toBe('/(auth)/login');
  });
});
