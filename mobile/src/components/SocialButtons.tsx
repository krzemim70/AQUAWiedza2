import * as AppleAuthentication from 'expo-apple-authentication';
import { useState } from 'react';
import { Platform, StyleSheet, View } from 'react-native';

import { SecondaryButton } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { ApiRequestError } from '@/lib/api';
import { collectSocialCredential, readSocialFlags, type SocialProvider } from '@/lib/socialLogin';
import { useSession } from '@/state/session';

/** Przyciski „Kontynuuj z Google” i „Zaloguj się przez Apple”; widoczne tylko, gdy serwer włączył dostawcę. */
export function SocialButtons({ onError }: { onError: (message: string | null) => void }) {
  const { state, signInSocial } = useSession();
  const [busy, setBusy] = useState(false);
  const flags = readSocialFlags(state.bootstrap);
  const showApple = flags.apple && Platform.OS === 'ios';
  const showGoogle = flags.google && Platform.OS !== 'web';

  if (!showApple && !showGoogle) {
    return null;
  }

  async function run(provider: SocialProvider) {
    if (busy) {
      return;
    }
    onError(null);
    setBusy(true);
    try {
      const result = await collectSocialCredential(provider);
      if (result.status === 'ok') {
        await signInSocial(result.credential);
      }
    } catch (error) {
      onError(error instanceof ApiRequestError ? error.message : 'Nie udało się zalogować. Spróbuj ponownie.');
    } finally {
      setBusy(false);
    }
  }

  return (
    <View style={styles.wrap}>
      {showGoogle ? (
        <SecondaryButton
          label="Kontynuuj z Google"
          onPress={() => {
            void run('google');
          }}
        />
      ) : null}
      {showApple ? (
        <AppleAuthentication.AppleAuthenticationButton
          buttonType={AppleAuthentication.AppleAuthenticationButtonType.SIGN_IN}
          buttonStyle={AppleAuthentication.AppleAuthenticationButtonStyle.BLACK}
          cornerRadius={8}
          style={styles.apple}
          onPress={() => {
            void run('apple');
          }}
        />
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  wrap: { gap: Spacing.md },
  apple: { width: '100%', height: 48 },
});
