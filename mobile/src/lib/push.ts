import {
  ApiRequestError,
  type ApiClient,
  type PushDevicePlatform,
} from '@/lib/api';

const EXPO_PUSH_TOKEN_REGEX = /^Expo(nent)?PushToken\[[A-Za-z0-9._-]{1,200}\]$/;

export function isValidExpoPushToken(token: string | null | undefined): boolean {
  return typeof token === 'string' && EXPO_PUSH_TOKEN_REGEX.test(token.trim());
}

export type PushPermissionResult = {
  granted: boolean;
  canAskAgain: boolean;
};

export type PushNotificationsDriver = {
  isSupportedPlatform(): PushDevicePlatform | null;
  isPhysicalDevice(): boolean;
  getPermissions(): Promise<PushPermissionResult>;
  requestPermissions(): Promise<PushPermissionResult>;
  getExpoPushToken(): Promise<string | null>;
  ensureAndroidChannel?(): Promise<void>;
};

export type PushTokenStorage = {
  getRegisteredToken(): Promise<string | null>;
  setRegisteredToken(token: string): Promise<void>;
  clearRegisteredToken(): Promise<void>;
  hasPrompted(): Promise<boolean>;
  markPrompted(): Promise<void>;
  clearPrompted(): Promise<void>;
};

export class MemoryPushTokenStorage implements PushTokenStorage {
  private token: string | null = null;
  private prompted = false;

  async getRegisteredToken(): Promise<string | null> {
    return this.token;
  }

  async setRegisteredToken(token: string): Promise<void> {
    this.token = token.trim();
  }

  async clearRegisteredToken(): Promise<void> {
    this.token = null;
  }

  async hasPrompted(): Promise<boolean> {
    return this.prompted;
  }

  async markPrompted(): Promise<void> {
    this.prompted = true;
  }

  async clearPrompted(): Promise<void> {
    this.prompted = false;
  }
}

export type PushRegistrationResult =
  | { status: 'registered'; expoToken: string; deviceId: number }
  | { status: 'already_registered'; expoToken: string }
  | { status: 'permission_denied' }
  | { status: 'already_prompted' }
  | { status: 'unsupported' }
  | { status: 'invalid_token' }
  | { status: 'error'; message: string };

export type PushUnregisterResult = {
  unregistered: boolean;
  deletedCount: number;
};

export type PushApiSubset = Pick<
  ApiClient,
  'registerPushDevice' | 'unregisterPushDeviceByToken'
>;

export type PushManagerOptions = {
  driver: PushNotificationsDriver;
  storage: PushTokenStorage;
  getDeviceName: () => string;
};

export function createPushManager(options: PushManagerOptions) {
  const { driver, storage, getDeviceName } = options;

  async function registerForReminders(
    api: PushApiSubset,
    opts?: { forcePrompt?: boolean }
  ): Promise<PushRegistrationResult> {
    const platform = driver.isSupportedPlatform();
    if (!platform || !driver.isPhysicalDevice()) {
      return { status: 'unsupported' };
    }

    try {
      const currentPerm = await driver.getPermissions();
      let granted = currentPerm.granted;

      if (!granted) {
        if (!opts?.forcePrompt && (await storage.hasPrompted())) {
          return { status: 'already_prompted' };
        }
        if (!currentPerm.canAskAgain) {
          await storage.markPrompted();
          return { status: 'permission_denied' };
        }
        await storage.markPrompted();
        const requested = await driver.requestPermissions();
        granted = requested.granted;
        if (!granted) {
          return { status: 'permission_denied' };
        }
      }

      const storedToken = await storage.getRegisteredToken();
      if (!opts?.forcePrompt && storedToken && isValidExpoPushToken(storedToken)) {
        return { status: 'already_registered', expoToken: storedToken };
      }

      await driver.ensureAndroidChannel?.();

      const expoToken = await driver.getExpoPushToken();
      if (!expoToken || !isValidExpoPushToken(expoToken)) {
        return { status: 'invalid_token' };
      }

      const device = await api.registerPushDevice(
        {
          expo_token: expoToken,
          platform,
          device_name: getDeviceName(),
        },
        {
          skipLimitHandler: true,
          skipSuccessHandler: true,
        }
      );

      await storage.setRegisteredToken(expoToken);
      return {
        status: 'registered',
        expoToken,
        deviceId: device.id,
      };
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? error.message
          : error instanceof Error && error.message.trim() !== ''
            ? error.message.trim()
            : 'Nie udało się zarejestrować powiadomień push.';
      return { status: 'error', message };
    }
  }

  async function unregisterOnLogout(api: PushApiSubset): Promise<PushUnregisterResult> {
    const storedToken = await storage.getRegisteredToken();
    let unregistered = false;
    let deletedCount = 0;

    try {
      if (storedToken) {
        const res = await api.unregisterPushDeviceByToken(storedToken, {
          skipLimitHandler: true,
          skipUnauthorizedHandler: true,
          skipSuccessHandler: true,
        });
        deletedCount = res.deleted_count;
        unregistered = true;
      }
    } catch {
      // Wylogowanie musi się dokończyć również przy braku połączenia lub wygasłej sesji.
    } finally {
      await storage.clearRegisteredToken();
      await storage.clearPrompted();
    }

    return { unregistered, deletedCount };
  }

  async function clearLocalState(): Promise<void> {
    await storage.clearRegisteredToken();
    await storage.clearPrompted();
  }

  return {
    registerForReminders,
    unregisterOnLogout,
    clearLocalState,
  };
}

export type PushManager = ReturnType<typeof createPushManager>;
