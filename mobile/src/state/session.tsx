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
import type {
  DeliveryAddressDraft,
  SessionCartAddressMemory,
  ShippingAddressDraft,
} from '@/lib/commerce';
import type { LimitNotice } from '@/lib/proLevel';
import { getDeviceName } from '@/lib/device';
import {
  syncKnowledgeBundle,
  type BundleSyncResult,
  type StoredKnowledgeBundle,
} from '@/lib/knowledgeBundle';
import {
  createOutboxQueue,
  type OutboxFlushResult,
  type OutboxQueue,
} from '@/lib/outbox';
import { createDefaultPushManager } from '@/lib/expoPushDriver';
import type { PushRegistrationResult } from '@/lib/push';
import { createDefaultKnowledgeBundleStore } from '@/lib/sqliteKnowledgeStore';
import { createDefaultOutboxStore } from '@/lib/sqliteOutboxStore';
import type { SocialCredential } from '@/lib/socialLogin';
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
  kbBundle: StoredKnowledgeBundle | null;
  kbSyncing: boolean;
  syncKnowledgeBundle: () => Promise<BundleSyncResult>;
  retryBootstrap: () => Promise<void>;
  signIn: (email: string, password: string) => Promise<void>;
  signInSocial: (credential: SocialCredential) => Promise<void>;
  register: (payload: RegisterPayload) => Promise<RegisterResponse>;
  enterGuestMode: () => void;
  acceptConsents: (payload: ConsentsPayload) => Promise<void>;
  refreshUser: () => Promise<UserProfile>;
  updateName: (name: string) => Promise<UserProfile>;
  signOut: () => Promise<void>;
  deleteAccount: (currentPassword: string) => Promise<void>;
  clearNotice: () => void;
  limitNotice: LimitNotice | null;
  showLimitNotice: (notice: LimitNotice) => void;
  dismissLimitNotice: () => void;
  registerPushForFirstReminder: (opts?: { forcePrompt?: boolean }) => Promise<PushRegistrationResult>;
  startProTrial: () => Promise<void>;
  cancelProTrial: () => Promise<void>;
  cartAddressMemory: SessionCartAddressMemory;
  rememberDeliveryAddress: (address: DeliveryAddressDraft) => void;
  rememberShippingAddress: (address: ShippingAddressDraft) => void;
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
  const [kbBundle, setKbBundle] = useState<StoredKnowledgeBundle | null>(null);
  const [kbSyncing, setKbSyncing] = useState(false);
  const appVersion = useMemo(() => readAppVersion(), []);
  const signingOutRef = useRef(false);
  const isAuthenticatedRef = useRef(false);
  const canSyncKbRef = useRef(false);
  const activeKbSyncRef = useRef<Promise<BundleSyncResult> | null>(null);
  const flushOutboxRef = useRef<() => Promise<OutboxFlushResult>>(async () => EMPTY_FLUSH_RESULT);
  const syncKbRef = useRef<() => Promise<BundleSyncResult>>(async () => ({
    status: 'unavailable',
    meta: null,
  }));

  useEffect(() => {
    isAuthenticatedRef.current = state.status === 'authenticated';
    canSyncKbRef.current = state.status === 'authenticated' || state.status === 'guest';
  }, [state.status]);

  const outbox = useMemo(
    () =>
      createOutboxQueue({
        store: createDefaultOutboxStore(),
      }),
    []
  );

  const kbStore = useMemo(() => createDefaultKnowledgeBundleStore(), []);
  const pushManager = useMemo(() => createDefaultPushManager(), []);

  useEffect(() => {
    let cancelled = false;
    void (async () => {
      try {
        const cached = await kbStore.loadBundle();
        if (!cancelled && cached) {
          setKbBundle(cached);
        }
      } catch {
        // Brak lokalnej paczki nie blokuje uruchomienia aplikacji.
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [kbStore]);

  useEffect(() => {
    return outbox.subscribe(() => {
      setOutboxRevision((prev) => prev + 1);
    });
  }, [outbox]);

  const [limitNotice, setLimitNotice] = useState<LimitNotice | null>(null);
  const [cartAddressMemory, setCartAddressMemory] = useState<SessionCartAddressMemory>({
    delivery: null,
    shipping: null,
  });

  const api = useMemo(
    () =>
      createApiClient({
        tokenStore: secureTokenStorage,
        onUnauthorized: () => {
          if (signingOutRef.current) {
            return;
          }
          void pushManager.clearLocalState();
          dispatch({
            type: 'SESSION_CLEARED',
            notice: 'Sesja wygasła. Zaloguj się ponownie.',
          });
        },
        onLimitReached: (notice) => setLimitNotice(notice),
        onConsentsRequired: (requiredVersion) => {
          dispatch({ type: 'CONSENTS_REQUIRED', requiredVersion });
        },
        onRequestSuccess: () => {
          if (isAuthenticatedRef.current) {
            void flushOutboxRef.current();
          }
        },
      }),
    [pushManager]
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
      sendReminderComplete: (occurrenceId, idempotencyKey) =>
        api.completeReminderOccurrence(occurrenceId, idempotencyKey, {
          skipSuccessHandler: true,
        }),
    });
  }, [api, outbox]);

  useEffect(() => {
    flushOutboxRef.current = flushOutbox;
  }, [flushOutbox]);

  const triggerKnowledgeSync = useCallback(async (): Promise<BundleSyncResult> => {
    if (activeKbSyncRef.current) {
      return activeKbSyncRef.current;
    }

    setKbSyncing(true);
    const task = (async () => {
      try {
        const result = await syncKnowledgeBundle({
          store: kbStore,
          fetchManifest: (opts) => api.getKnowledgeBundleManifest(opts),
          downloadBundle: (version, opts) => api.downloadKnowledgeBundle(version, opts),
        });
        if (result.status === 'updated' || result.status === 'fallback_basic') {
          const loaded = await kbStore.loadBundle();
          if (loaded) {
            setKbBundle(loaded);
          }
        }
        return result;
      } finally {
        setKbSyncing(false);
        activeKbSyncRef.current = null;
      }
    })();

    activeKbSyncRef.current = task;
    return task;
  }, [api, kbStore]);

  useEffect(() => {
    syncKbRef.current = triggerKnowledgeSync;
  }, [triggerKnowledgeSync]);

  // Kolejka offline należy do konkretnego użytkownika; przy zmianie lub utracie sesji wpisy innych znikają.
  const sessionUserId = state.status === 'authenticated' ? (state.user?.id ?? null) : null;
  const sessionUserTier = state.status === 'authenticated' ? (state.user?.tier ?? null) : null;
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

  useEffect(() => {
    setCartAddressMemory({ delivery: null, shipping: null });
  }, [sessionUserId]);

  // Pobranie paczki wiedzy offline przy pierwszym starcie, wejściu w tryb gościa lub zmianie poziomu konta.
  const canSyncKb = state.status === 'authenticated' || state.status === 'guest';
  useEffect(() => {
    if (canSyncKb) {
      void triggerKnowledgeSync();
    }
  }, [canSyncKb, sessionUserId, sessionUserTier, triggerKnowledgeSync]);

  // Automatyczna synchronizacja kolejki offline i paczki wiedzy po powrocie aplikacji na pierwszy plan.
  useEffect(() => {
    const subscription = AppState.addEventListener('change', (nextState) => {
      if (nextState === 'active') {
        if (isAuthenticatedRef.current) {
          void flushOutboxRef.current();
        }
        if (canSyncKbRef.current) {
          void syncKbRef.current();
        }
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

  const signInSocial = useCallback(
    async (credential: SocialCredential) => {
      const result = await api.socialLogin({
        provider: credential.provider,
        id_token: credential.idToken,
        device_name: getDeviceName(),
        ...(credential.fullName ? { full_name: credential.fullName } : {}),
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
      await pushManager.unregisterOnLogout(api);
      await api.logout();
    } catch {
      // Token lokalny i tak usuwamy, nawet gdy serwer jest niedostępny lub token wygasł.
    } finally {
      await pushManager.clearLocalState();
      await secureTokenStorage.clearToken();
      await outbox.clearAll();
      const meta = await kbStore.getMeta();
      if (meta?.variant === 'full') {
        await kbStore.clear();
        setKbBundle(null);
      }
      signingOutRef.current = false;
      dispatch({ type: 'SESSION_CLEARED', notice: null });
    }
  }, [api, kbStore, outbox, pushManager]);

  const deleteAccount = useCallback(
    async (currentPassword: string) => {
      signingOutRef.current = true;
      try {
        await api.deleteMe(currentPassword);
        await pushManager.clearLocalState();
        await secureTokenStorage.clearToken();
        await outbox.clearAll();
        const meta = await kbStore.getMeta();
        if (meta?.variant === 'full') {
          await kbStore.clear();
          setKbBundle(null);
        }
        dispatch({
          type: 'SESSION_CLEARED',
          notice: 'Konto zostało usunięte.',
        });
      } finally {
        signingOutRef.current = false;
      }
    },
    [api, kbStore, outbox, pushManager]
  );

  const showLimitNotice = useCallback((notice: LimitNotice) => setLimitNotice(notice), []);
  const dismissLimitNotice = useCallback(() => setLimitNotice(null), []);

  const registerPushForFirstReminder = useCallback(
    async (opts?: { forcePrompt?: boolean }): Promise<PushRegistrationResult> => {
      if (!isAuthenticatedRef.current) {
        return { status: 'unsupported' };
      }
      return pushManager.registerForReminders(api, opts);
    },
    [api, pushManager]
  );

  const startProTrial = useCallback(async () => {
    await api.startProTrial();
    dispatch({ type: 'USER_UPDATED', user: await api.getMe() });
    setLimitNotice(null);
  }, [api]);

  const cancelProTrial = useCallback(async () => {
    await api.cancelProTrial();
    dispatch({ type: 'USER_UPDATED', user: await api.getMe() });
  }, [api]);

  const rememberDeliveryAddress = useCallback((address: DeliveryAddressDraft) => {
    setCartAddressMemory((prev) => ({
      ...prev,
      delivery: {
        locality_id: address.locality_id,
        street: address.street.trim(),
        postal_code: address.postal_code.trim(),
      },
    }));
  }, []);

  const rememberShippingAddress = useCallback((address: ShippingAddressDraft) => {
    setCartAddressMemory((prev) => ({
      ...prev,
      shipping: {
        recipient_name: address.recipient_name.trim(),
        street: address.street.trim(),
        postal_code: address.postal_code.trim(),
        city: address.city.trim(),
        phone: address.phone.trim(),
      },
    }));
  }, []);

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
      kbBundle,
      kbSyncing,
      syncKnowledgeBundle: triggerKnowledgeSync,
      retryBootstrap: initialize,
      signIn,
      signInSocial,
      register,
      enterGuestMode,
      acceptConsents,
      refreshUser,
      updateName,
      signOut,
      deleteAccount,
      clearNotice,
      limitNotice,
      showLimitNotice,
      dismissLimitNotice,
      registerPushForFirstReminder,
      startProTrial,
      cancelProTrial,
      cartAddressMemory,
      rememberDeliveryAddress,
      rememberShippingAddress,
    }),
    [
      state,
      appVersion,
      api,
      outbox,
      outboxRevision,
      flushOutbox,
      kbBundle,
      kbSyncing,
      triggerKnowledgeSync,
      initialize,
      signIn,
      signInSocial,
      register,
      enterGuestMode,
      acceptConsents,
      refreshUser,
      updateName,
      signOut,
      deleteAccount,
      clearNotice,
      limitNotice,
      showLimitNotice,
      dismissLimitNotice,
      registerPushForFirstReminder,
      startProTrial,
      cancelProTrial,
      cartAddressMemory,
      rememberDeliveryAddress,
      rememberShippingAddress,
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
