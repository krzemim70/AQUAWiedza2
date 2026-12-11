export type SocialProvider = 'google' | 'apple';

export type SocialCredential = {
  provider: SocialProvider;
  idToken: string;
  /** Apple podaje imię i nazwisko tylko przy pierwszym logowaniu. */
  fullName: string | null;
};

export type SocialResult = { status: 'ok'; credential: SocialCredential } | { status: 'cancelled' };

export type SocialLoginFlags = { google: boolean; apple: boolean };

type AppleRaw = {
  identityToken: string | null;
  fullName: { givenName?: string | null; familyName?: string | null } | null;
};

type GoogleRaw = { type: 'success'; data: { idToken: string | null } } | { type: 'cancelled' };

/** Natywne okna logowania; wstrzykiwane w testach. */
export type SocialNative = {
  google: () => Promise<GoogleRaw>;
  apple: () => Promise<AppleRaw>;
};

const CANCEL_CODES = new Set(['ERR_REQUEST_CANCELED', 'SIGN_IN_CANCELLED', '-5', '12501']);

export function isCancelError(error: unknown): boolean {
  const code = (error as { code?: unknown } | null)?.code;
  return code !== undefined && code !== null && CANCEL_CODES.has(String(code));
}

export function appleFullName(name: AppleRaw['fullName']): string | null {
  const full = [name?.givenName, name?.familyName]
    .map((part) => (part ?? '').trim())
    .filter((part) => part !== '')
    .join(' ');
  return full === '' ? null : full;
}

export function readSocialFlags(bootstrap: { social_login?: Partial<SocialLoginFlags> } | null | undefined): SocialLoginFlags {
  return { google: bootstrap?.social_login?.google === true, apple: bootstrap?.social_login?.apple === true };
}

/** Anulowanie przez użytkownika daje `cancelled` (bez błędu); inne błędy są rzucane dalej. */
export async function collectSocialCredential(
  provider: SocialProvider,
  native: SocialNative = nativeLogin
): Promise<SocialResult> {
  try {
    if (provider === 'google') {
      const response = await native.google();
      if (response.type !== 'success') {
        return { status: 'cancelled' };
      }
      if (!response.data.idToken) {
        throw new Error('Brak tokenu logowania');
      }
      return { status: 'ok', credential: { provider, idToken: response.data.idToken, fullName: null } };
    }

    const credential = await native.apple();
    if (!credential.identityToken) {
      throw new Error('Brak tokenu logowania');
    }
    return {
      status: 'ok',
      credential: { provider, idToken: credential.identityToken, fullName: appleFullName(credential.fullName) },
    };
  } catch (error) {
    if (isCancelError(error)) {
      return { status: 'cancelled' };
    }
    throw error;
  }
}

const nativeLogin: SocialNative = {
  google: async () => {
    const { GoogleSignin } = await import('@react-native-google-signin/google-signin');
    GoogleSignin.configure({
      webClientId: process.env.EXPO_PUBLIC_GOOGLE_WEB_CLIENT_ID,
      iosClientId: process.env.EXPO_PUBLIC_GOOGLE_IOS_CLIENT_ID,
    });
    return (await GoogleSignin.signIn()) as GoogleRaw;
  },
  apple: async () => {
    const Apple = await import('expo-apple-authentication');
    return Apple.signInAsync({
      requestedScopes: [Apple.AppleAuthenticationScope.FULL_NAME, Apple.AppleAuthenticationScope.EMAIL],
    });
  },
};
