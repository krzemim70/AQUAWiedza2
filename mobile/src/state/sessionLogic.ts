import type { BootstrapData, UserProfile } from '@/lib/api';
import { isVersionLower } from '@/lib/version';

export type SessionStatus =
  | 'loading'
  | 'blocked_disabled'
  | 'blocked_outdated'
  | 'bootstrap_error'
  | 'unauthenticated'
  | 'guest'
  | 'consents_required'
  | 'authenticated';

export type SessionState = {
  status: SessionStatus;
  user: UserProfile | null;
  bootstrap: BootstrapData | null;
  errorMessage: string | null;
  noticeMessage: string | null;
  requiredConsentVersion: string | null;
};

export type SessionAction =
  | { type: 'BOOTSTRAP_STARTED' }
  | { type: 'BOOTSTRAP_DISABLED'; bootstrap: BootstrapData }
  | { type: 'BOOTSTRAP_OUTDATED'; bootstrap: BootstrapData }
  | { type: 'BOOTSTRAP_ERROR'; message: string }
  | { type: 'BOOTSTRAP_READY'; bootstrap: BootstrapData }
  | { type: 'SESSION_UNAUTHENTICATED'; notice?: string | null }
  | { type: 'ENTER_GUEST' }
  | { type: 'AUTH_SUCCESS'; user: UserProfile }
  | { type: 'CONSENTS_REQUIRED'; requiredVersion?: string | null }
  | { type: 'CONSENTS_ACCEPTED'; user: UserProfile }
  | { type: 'USER_UPDATED'; user: UserProfile }
  | { type: 'SESSION_CLEARED'; notice?: string | null }
  | { type: 'CLEAR_NOTICE' };

export const initialSessionState: SessionState = {
  status: 'loading',
  user: null,
  bootstrap: null,
  errorMessage: null,
  noticeMessage: null,
  requiredConsentVersion: null,
};

export type BootstrapVerdict = 'ready' | 'blocked_disabled' | 'blocked_outdated';

export function evaluateBootstrap(
  bootstrap: Pick<BootstrapData, 'enabled' | 'min_app_version'>,
  appVersion: string
): BootstrapVerdict {
  if (!bootstrap.enabled) {
    return 'blocked_disabled';
  }
  if (isVersionLower(appVersion, bootstrap.min_app_version)) {
    return 'blocked_outdated';
  }
  return 'ready';
}

export function sessionReducer(state: SessionState, action: SessionAction): SessionState {
  switch (action.type) {
    case 'BOOTSTRAP_STARTED':
      return {
        ...state,
        status: 'loading',
        errorMessage: null,
      };

    case 'BOOTSTRAP_DISABLED':
      return {
        ...state,
        status: 'blocked_disabled',
        bootstrap: action.bootstrap,
        user: null,
        errorMessage: null,
      };

    case 'BOOTSTRAP_OUTDATED':
      return {
        ...state,
        status: 'blocked_outdated',
        bootstrap: action.bootstrap,
        user: null,
        errorMessage: null,
      };

    case 'BOOTSTRAP_ERROR':
      return {
        ...state,
        status: 'bootstrap_error',
        errorMessage: action.message,
      };

    case 'BOOTSTRAP_READY':
      return {
        ...state,
        bootstrap: action.bootstrap,
        errorMessage: null,
      };

    case 'SESSION_UNAUTHENTICATED':
      return {
        ...state,
        status: 'unauthenticated',
        user: null,
        requiredConsentVersion: null,
        noticeMessage: action.notice ?? state.noticeMessage,
      };

    case 'ENTER_GUEST':
      return {
        ...state,
        status: 'guest',
        user: null,
        requiredConsentVersion: null,
        noticeMessage: null,
      };

    case 'AUTH_SUCCESS':
      if (!action.user.consents_current) {
        return {
          ...state,
          status: 'consents_required',
          user: action.user,
          noticeMessage: null,
          requiredConsentVersion: state.bootstrap?.consents.version ?? null,
        };
      }
      return {
        ...state,
        status: 'authenticated',
        user: action.user,
        noticeMessage: null,
        requiredConsentVersion: null,
      };

    case 'CONSENTS_REQUIRED':
      return {
        ...state,
        status: 'consents_required',
        requiredConsentVersion:
          action.requiredVersion ?? state.bootstrap?.consents.version ?? state.requiredConsentVersion,
      };

    case 'CONSENTS_ACCEPTED':
      return {
        ...state,
        status: 'authenticated',
        user: action.user,
        requiredConsentVersion: null,
        noticeMessage: null,
      };

    case 'USER_UPDATED':
      return {
        ...state,
        user: action.user,
      };

    case 'SESSION_CLEARED':
      return {
        ...state,
        status: 'unauthenticated',
        user: null,
        requiredConsentVersion: null,
        noticeMessage: action.notice ?? null,
      };

    case 'CLEAR_NOTICE':
      return {
        ...state,
        noticeMessage: null,
      };
  }
}

export type NavigationTarget = '/(auth)/login' | '/(auth)/consents' | '/(tabs)/pulpit' | null;

export function resolveNavigationTarget(
  status: SessionStatus,
  segments: readonly string[]
): NavigationTarget {
  const firstSegment = segments[0];
  const secondSegment = segments[1];
  const inAuthGroup = firstSegment === '(auth)';
  const inTabsGroup = firstSegment === '(tabs)';
  const inTankGroup = firstSegment === 'tank';
  const inAccountFeatureGroup =
    firstSegment === 'plans' ||
    firstSegment === 'cart' ||
    firstSegment === 'orders' ||
    firstSegment === 'watches' ||
    firstSegment === 'calendar' ||
    firstSegment === 'notifications';
  const inSharedToolRoute =
    firstSegment === 'scanner' ||
    firstSegment === 'catalog' ||
    firstSegment === 'advisor' ||
    firstSegment === 'calculators';
  const onConsentsScreen = inAuthGroup && secondSegment === 'consents';

  if (
    status === 'loading' ||
    status === 'blocked_disabled' ||
    status === 'blocked_outdated' ||
    status === 'bootstrap_error'
  ) {
    return null;
  }

  if (status === 'consents_required') {
    return onConsentsScreen ? null : '/(auth)/consents';
  }

  if (status === 'authenticated') {
    return inTabsGroup || inTankGroup || inAccountFeatureGroup || inSharedToolRoute
      ? null
      : '/(tabs)/pulpit';
  }

  if (status === 'guest') {
    if (onConsentsScreen || inTankGroup || inAccountFeatureGroup) {
      return '/(tabs)/pulpit';
    }
    if (!inTabsGroup && !inAuthGroup && !inSharedToolRoute) {
      return '/(tabs)/pulpit';
    }
    return null;
  }

  // status === 'unauthenticated'
  if (inAuthGroup && !onConsentsScreen) {
    return null;
  }
  return '/(auth)/login';
}
