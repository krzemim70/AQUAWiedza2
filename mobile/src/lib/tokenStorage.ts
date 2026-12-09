import * as SecureStore from 'expo-secure-store';

import type { ApiTokenStore } from '@/lib/api';

const TOKEN_KEY = 'aikwarium.auth.token';

const SECURE_OPTIONS: SecureStore.SecureStoreOptions = {
  keychainAccessible: SecureStore.AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY,
};

export interface TokenStorage extends ApiTokenStore {
  setToken(token: string): Promise<void>;
}

let inMemoryFallbackToken: string | null = null;

async function canUseSecureStore(): Promise<boolean> {
  try {
    return await SecureStore.isAvailableAsync();
  } catch {
    return false;
  }
}

export const secureTokenStorage: TokenStorage = {
  async getToken(): Promise<string | null> {
    if (await canUseSecureStore()) {
      const value = await SecureStore.getItemAsync(TOKEN_KEY, SECURE_OPTIONS);
      return value && value.trim() !== '' ? value : null;
    }
    return inMemoryFallbackToken;
  },

  async setToken(token: string): Promise<void> {
    const trimmed = token.trim();
    if (await canUseSecureStore()) {
      await SecureStore.setItemAsync(TOKEN_KEY, trimmed, SECURE_OPTIONS);
      return;
    }
    inMemoryFallbackToken = trimmed;
  },

  async clearToken(): Promise<void> {
    inMemoryFallbackToken = null;
    if (await canUseSecureStore()) {
      await SecureStore.deleteItemAsync(TOKEN_KEY, SECURE_OPTIONS);
    }
  },
};
