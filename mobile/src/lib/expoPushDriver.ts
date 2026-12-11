import Constants from 'expo-constants';
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import * as SecureStore from 'expo-secure-store';
import { Platform } from 'react-native';

import type { PushDevicePlatform } from '@/lib/api';
import { getDeviceName } from '@/lib/device';
import {
  createPushManager,
  type PushManager,
  type PushNotificationsDriver,
  type PushPermissionResult,
  type PushTokenStorage,
} from '@/lib/push';

const PUSH_TOKEN_KEY = 'aikwarium.push.token';
const PUSH_PROMPTED_KEY = 'aikwarium.push.prompted';

const SECURE_OPTIONS: SecureStore.SecureStoreOptions = {
  keychainAccessible: SecureStore.AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY,
};

let memoryTokenFallback: string | null = null;
let memoryPromptedFallback = false;

async function canUseSecureStore(): Promise<boolean> {
  try {
    return await SecureStore.isAvailableAsync();
  } catch {
    return false;
  }
}

export const securePushTokenStorage: PushTokenStorage = {
  async getRegisteredToken(): Promise<string | null> {
    if (await canUseSecureStore()) {
      const value = await SecureStore.getItemAsync(PUSH_TOKEN_KEY, SECURE_OPTIONS);
      return value && value.trim() !== '' ? value.trim() : null;
    }
    return memoryTokenFallback;
  },

  async setRegisteredToken(token: string): Promise<void> {
    const trimmed = token.trim();
    if (await canUseSecureStore()) {
      await SecureStore.setItemAsync(PUSH_TOKEN_KEY, trimmed, SECURE_OPTIONS);
      return;
    }
    memoryTokenFallback = trimmed;
  },

  async clearRegisteredToken(): Promise<void> {
    memoryTokenFallback = null;
    if (await canUseSecureStore()) {
      await SecureStore.deleteItemAsync(PUSH_TOKEN_KEY, SECURE_OPTIONS);
    }
  },

  async hasPrompted(): Promise<boolean> {
    if (await canUseSecureStore()) {
      const value = await SecureStore.getItemAsync(PUSH_PROMPTED_KEY, SECURE_OPTIONS);
      return value === '1';
    }
    return memoryPromptedFallback;
  },

  async markPrompted(): Promise<void> {
    if (await canUseSecureStore()) {
      await SecureStore.setItemAsync(PUSH_PROMPTED_KEY, '1', SECURE_OPTIONS);
      return;
    }
    memoryPromptedFallback = true;
  },

  async clearPrompted(): Promise<void> {
    memoryPromptedFallback = false;
    if (await canUseSecureStore()) {
      await SecureStore.deleteItemAsync(PUSH_PROMPTED_KEY, SECURE_OPTIONS);
    }
  },
};

function readEasProjectId(): string | undefined {
  const extra = Constants.expoConfig?.extra as Record<string, unknown> | undefined;
  const eas = extra?.eas as Record<string, unknown> | undefined;
  if (typeof eas?.projectId === 'string' && eas.projectId.trim() !== '') {
    return eas.projectId.trim();
  }
  const easConfig = (Constants as unknown as { easConfig?: { projectId?: unknown } }).easConfig;
  if (typeof easConfig?.projectId === 'string' && easConfig.projectId.trim() !== '') {
    return easConfig.projectId.trim();
  }
  return undefined;
}

export function createExpoPushDriver(): PushNotificationsDriver {
  return {
    isSupportedPlatform(): PushDevicePlatform | null {
      if (Platform.OS === 'ios') {
        return 'ios';
      }
      if (Platform.OS === 'android') {
        return 'android';
      }
      return null;
    },

    isPhysicalDevice(): boolean {
      return Boolean(Device.isDevice);
    },

    async getPermissions(): Promise<PushPermissionResult> {
      const settings = await Notifications.getPermissionsAsync();
      const granted =
        Boolean(settings.granted) ||
        settings.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;
      return {
        granted,
        canAskAgain: settings.canAskAgain !== false,
      };
    },

    async requestPermissions(): Promise<PushPermissionResult> {
      const settings = await Notifications.requestPermissionsAsync({
        ios: {
          allowAlert: true,
          allowBadge: true,
          allowSound: true,
        },
      });
      const granted =
        Boolean(settings.granted) ||
        settings.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;
      return {
        granted,
        canAskAgain: settings.canAskAgain !== false,
      };
    },

    async getExpoPushToken(): Promise<string | null> {
      const projectId = readEasProjectId();
      const result = await Notifications.getExpoPushTokenAsync(
        projectId ? { projectId } : undefined
      );
      return typeof result.data === 'string' && result.data.trim() !== ''
        ? result.data.trim()
        : null;
    },

    async ensureAndroidChannel(): Promise<void> {
      if (Platform.OS === 'android') {
        await Notifications.setNotificationChannelAsync('reminders', {
          name: 'Przypomnienia',
          importance: Notifications.AndroidImportance.DEFAULT,
        });
      }
    },
  };
}

export function createDefaultPushManager(): PushManager {
  return createPushManager({
    driver: createExpoPushDriver(),
    storage: securePushTokenStorage,
    getDeviceName,
  });
}
