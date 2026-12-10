import Constants from 'expo-constants';
import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useReducer,
  useRef,
  useState,
  type ReactNode,
} from 'react';
import { AppState } from 'react-native';

import {
  ApiRequestError,
  createApiClient,
  type ApiClient,
  type ConsentsPayload,
  type RegisterPayload,
  type RegisterResponse,
  type UserProfile,
} from '@/lib/api';
import { getDeviceName } from '@/lib/device';
import {
  createOutboxQueue,
  type OutboxFlushResult,
  type OutboxQueue,
} from '@/lib/outbox';
import { createDefaultOutboxStore } from '@/lib/sqliteOutboxStore';
import { secureTokenStorage } from '@/lib/tokenStorage';
import {
  evaluateBootstrap,
  initialSessionState,
  sessionReducer,
  type SessionState,
} from '@/state/sessionLogic';

function readAppVersion(): string {
  const version = Constants.expoConfig?.version;
  return typeof version === 'string' && version.trim() !== '' ? version.trim() : '1.0.0';
}

export type SessionContextValue = {
  state: SessionState;
  isGuest: boolean;
  isAuthenticated: boolean;
  appVersion: string;
  api: ApiClient;
  outbox: OutboxQueue;
  outboxRevision: number;
  flushOutbox: () => Promise<OutboxFlushResult>;
  retryBootstrap: () => Promise<void>;
  signIn: (email: string, password: string) => Promise<void>;
  register: (payload: RegisterPayload) => Promise<RegisterResponse>;
  enterGuestMode: () => void;
  acceptConsents: (payload: ConsentsPayload) => Promise<void>;
  refreshUser: () => Promise<UserProfile>;
  updateName: (name: string) => Promise<UserProfile>;
  signOut: () => Promise<void>;
  deleteAccount: (currentPassword: string) => Promise<void>;
  clearNotice: () => void;
};

const SessionContext = createContext<SessionContextValue | null>(null);

const EMPTY_FLUSH_RESULT: OutboxFlushResult = {
  sent: 0,
  retried: 0,
  rejected: 0,
  stoppedEarly: false,
};

export function SessionProvider({ children }: { children: ReactNode }) {
  const [state, dispatch] = useReducer(sessionReducer, initialSessionState);
  const [outboxRevision, setOutboxRevision] = useState(0);
  const appVersion = useMemo(() => readAppVersion(), []);
  const signingOutRef = useRef(false);
  const isAuthenticatedRef = useRef(false);
  const flushOutboxRef = useRef<() => Promise<OutboxFlushResult>>(async () => EMPTY_FLUSH_RESULT);

  useEffect(() => {
    isAuthenticatedRef.current = state.status === 'authenticated';
  }, [state.status]);

  const outbox = useMemo(
    () =>
      createOutboxQueue({
        store: createDefaultOutboxStore(),
      }),
    []
  );

  useEffect(() => {
    return outbox.subscribe(() => {
      setOutboxRevision((prev) => prev + 1);
    });
  }, [outbox]);

  const api = useMemo(
    () =>
      createApiClient({
        tokenStore: secureTokenStorage,
        onUnauthorized: () => {
          if (signingOutRef.current) {
            return;
          }
          dispatch({
            type: 'SESSION_CLEARED',
            notice: 'Sesja wygasła. Zaloguj się ponownie.',
          });
        },
        onConsentsRequired: (requiredVersion) => {
          dispatch({ type: 'CONSENTS_REQUIRED', requiredVersion });
        },
        onRequestSuccess: () => {
          if (isAuthenticatedRef.current) {
            void flushOutboxRef.current();
          }
        },
      }),
    []
  );

  const flushOutbox = useCallback(async (): Promise<OutboxFlushResult> => {
    if (!isAuthenticatedRef.current) {
      return EMPTY_FLUSH_RESULT;
    }
    return outbox.flush({
      sendMeasurement: (tankId, payload) =>
        api.saveMeasurement(tankId, payload, { skipSuccessHandler: true }),
      sendSupplyEvent: (supplyId, payload) =>
        api.recordSupplyEvent(supplyId, payload, { skipSuccessHandler: true }),
    });
  }, [api, outbox]);

  useEffect(() => {
    flushOutboxRef.current = flushOutbox;
  }, [flushOutbox]);

  // Kolejka offline należy do konkretnego użytkownika; przy zmianie lub utracie sesji wpisy innych znikają.
  const sessionUserId = state.status === 'authenticated' ? (state.user?.id ?? null) : null;
  const clearsQueue = state.status === 'unauthenticated' || state.status === 'guest';
  useEffect(() => {
    void (async () => {
      if (sessionUserId !== null) {
        await outbox.setUser(sessionUserId);
        void flushOutbox();
      } else if (clearsQueue) {
        await outbox.setUser(null);
      }
    })();
  }, [sessionUserId, clearsQueue, outbox, flushOutbox]);

  // Automatyczna synchronizacja kolejki offline po powrocie aplikacji na pierwszy plan.
  useEffect(() => {
    const subscription = AppState.addEventListener('change', (nextState) => {
      if (nextState === 'active' && isAuthenticatedRef.current) {
        void flushOutboxRef.current();
      }
    });

    return () => {
      subscription.remove();
    };
  }, []);

  const initialize = useCallback(async () => {
    dispatch({ type: 'BOOTSTRAP_STARTED' });

    let bootstrap;
    try {
      bootstrap = await api.bootstrap();
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? error.message
          : 'Brak połączenia';
      dispatch({ type: 'BOOTSTRAP_ERROR', message });
      return;
    }

    const verdict = evaluateBootstrap(bootstrap, appVersion);
    if (verdict === 'blocked_disabled') {
      dispatch({ type: 'BOOTSTRAP_DISABLED', bootstrap });
      return;
    }
    if (verdict === 'blocked_outdated') {
      dispatch({ type: 'BOOTSTRAP_OUTDATED', bootstrap });
      return;
    }

    dispatch({ type: 'BOOTSTRAP_READY', bootstrap });

    const token = await secureTokenStorage.getToken();
    if (!token) {
      dispatch({ type: 'SESSION_UNAUTHENTICATED' });
      return;
    }

    try {
      const user = await api.getMe();
      dispatch({ type: 'AUTH_SUCCESS', user });
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 401 || error.code === 'consents_required') {
          return;
        }
        if (error.code === 'api_disabled') {
          dispatch({
            type: 'BOOTSTRAP_DISABLED',
            bootstrap: { ...bootstrap, enabled: false },
          });
          return;
        }
        if (error.code === 'account_suspended' || error.code === 'email_unverified') {
          await secureTokenStorage.clearToken();
          dispatch({ type: 'SESSION_CLEARED', notice: error.message });
          return;
        }
        dispatch({ type: 'BOOTSTRAP_ERROR', message: error.message });
        return;
      }
      dispatch({ type: 'BOOTSTRAP_ERROR', message: 'Brak połączenia' });
    }
  }, [api, appVersion]);

  useEffect(() => {
    void initialize();
  }, [initialize]);

  const signIn = useCallback(
    async (email: string, password: string) => {
      const result = await api.login({
        email: email.trim(),
        password,
        device_name: getDeviceName(),
      });
      await secureTokenStorage.setToken(result.token);
      dispatch({ type: 'AUTH_SUCCESS', user: result.user });
    },
    [api]
  );

  const register = useCallback(
    async (payload: RegisterPayload): Promise<RegisterResponse> => {
      return api.register({
        ...payload,
        name: payload.name.trim(),
        email: payload.email.trim(),
      });
    },
    [api]
  );

  const enterGuestMode = useCallback(() => {
    dispatch({ type: 'ENTER_GUEST' });
  }, []);

  const acceptConsents = useCallback(
    async (payload: ConsentsPayload) => {
      await api.acceptConsents(payload);
      const user = await api.getMe();
      dispatch({ type: 'CONSENTS_ACCEPTED', user });
    },
    [api]
  );

  const refreshUser = useCallback(async () => {
    const user = await api.getMe();
    dispatch({ type: 'USER_UPDATED', user });
    return user;
  }, [api]);

  const updateName = useCallback(
    async (name: string) => {
      const updated = await api.updateMe({ name: name.trim() });
      dispatch({ type: 'USER_UPDATED', user: updated });
      return updated;
    },
    [api]
  );

  const signOut = useCallback(async () => {
    signingOutRef.current = true;
    try {
      await api.logout();
    } catch {
      // Token lokalny i tak usuwamy, nawet gdy serwer jest niedostępny lub token wygasł.
    } finally {
      await secureTokenStorage.clearToken();
      await outbox.clearAll();
      signingOutRef.current = false;
      dispatch({ type: 'SESSION_CLEARED', notice: null });
    }
  }, [api, outbox]);

  const deleteAccount = useCallback(
    async (currentPassword: string) => {
      signingOutRef.current = true;
      try {
        await api.deleteMe(currentPassword);
        await secureTokenStorage.clearToken();
        await outbox.clearAll();
        dispatch({
          type: 'SESSION_CLEARED',
          notice: 'Konto zostało usunięte.',
        });
      } finally {
        signingOutRef.current = false;
      }
    },
    [api, outbox]
  );

  const clearNotice = useCallback(() => {
    dispatch({ type: 'CLEAR_NOTICE' });
  }, []);

  const value = useMemo<SessionContextValue>(
    () => ({
      state,
      isGuest: state.status === 'guest',
      isAuthenticated: state.status === 'authenticated',
      appVersion,
      api,
      outbox,
      outboxRevision,
      flushOutbox,
      retryBootstrap: initialize,
      signIn,
      register,
      enterGuestMode,
      acceptConsents,
      refreshUser,
      updateName,
      signOut,
      deleteAccount,
      clearNotice,
    }),
    [
      state,
      appVersion,
      api,
      outbox,
      outboxRevision,
      flushOutbox,
      initialize,
      signIn,
      register,
      enterGuestMode,
      acceptConsents,
      refreshUser,
      updateName,
      signOut,
      deleteAccount,
      clearNotice,
    ]
  );

  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>;
}

export function useSession(): SessionContextValue {
  const ctx = useContext(SessionContext);
  if (!ctx) {
    throw new Error('useSession musi być używany wewnątrz SessionProvider.');
  }
  return ctx;
}
