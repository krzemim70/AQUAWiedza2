import { useRouter } from 'expo-router';
import { useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { SocialButtons } from '@/components/SocialButtons';
import { Banner, LinkButton, PrimaryButton, SecondaryButton, TextField } from '@/components/ui';
import { Colors, FontFamily, Spacing } from '@/constants/theme';
import { ApiRequestError } from '@/lib/api';
import { useSession } from '@/state/session';

export default function LoginScreen() {
  const router = useRouter();
  const { state, signIn, enterGuestMode, clearNotice } = useSession();

  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [emailError, setEmailError] = useState<string | null>(null);
  const [passwordError, setPasswordError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  async function handleSubmit() {
    clearNotice();
    setFormError(null);
    setEmailError(null);
    setPasswordError(null);

    const trimmedEmail = email.trim();
    let hasError = false;
    if (trimmedEmail === '') {
      setEmailError('Podaj adres e-mail.');
      hasError = true;
    }
    if (password === '') {
      setPasswordError('Podaj hasło.');
      hasError = true;
    }
    if (hasError) {
      return;
    }

    setSubmitting(true);
    try {
      await signIn(trimmedEmail, password);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.fieldErrors.email?.[0]) {
          setEmailError(error.fieldErrors.email[0]);
        }
        if (error.fieldErrors.password?.[0]) {
          setPasswordError(error.fieldErrors.password[0]);
        }
        if (!error.fieldErrors.email?.[0] && !error.fieldErrors.password?.[0]) {
          setFormError(error.message);
        }
      } else {
        setFormError('Brak połączenia');
      }
    } finally {
      setSubmitting(false);
    }
  }

  function handleContinueAsGuest() {
    clearNotice();
    enterGuestMode();
    router.replace('/(tabs)/pulpit');
  }

  return (
    <SafeAreaView style={styles.safeArea}>
      <KeyboardAvoidingView
        style={styles.flex}
        behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView
          contentContainerStyle={styles.scrollContent}
          keyboardShouldPersistTaps="handled">
          <View style={styles.container}>
            <View style={styles.header}>
              <Text style={styles.brand}>Aikwarium</Text>
              <Text style={styles.title}>Zaloguj się</Text>
              <Text style={styles.subtitle}>
                Zapisz zbiorniki, pomiary wody i prognozę zapasów na jednym koncie.
              </Text>
            </View>

            {state.noticeMessage ? <Banner variant="info" message={state.noticeMessage} /> : null}
            {formError ? <Banner variant="error" message={formError} /> : null}

            <View style={styles.form}>
              <TextField
                label="Adres e-mail"
                value={email}
                onChangeText={(value) => {
                  setEmail(value);
                  if (emailError) {
                    setEmailError(null);
                  }
                }}
                placeholder="jan@example.pl"
                keyboardType="email-address"
                autoCapitalize="none"
                autoComplete="email"
                textContentType="emailAddress"
                returnKeyType="next"
                error={emailError}
              />

              <TextField
                label="Hasło"
                value={password}
                onChangeText={(value) => {
                  setPassword(value);
                  if (passwordError) {
                    setPasswordError(null);
                  }
                }}
                placeholder="Wpisz hasło"
                secureTextEntry
                autoCapitalize="none"
                autoComplete="password"
                textContentType="password"
                returnKeyType="done"
                onSubmitEditing={() => {
                  void handleSubmit();
                }}
                error={passwordError}
              />

              <View style={styles.actions}>
                <PrimaryButton
                  label="Zaloguj się"
                  loading={submitting}
                  onPress={() => {
                    void handleSubmit();
                  }}
                />
                <SocialButtons onError={setFormError} />
                <SecondaryButton label="Kontynuuj bez konta" onPress={handleContinueAsGuest} />
              </View>
            </View>

            <View style={styles.footer}>
              <LinkButton
                label="Nie masz konta? Załóż konto"
                onPress={() => {
                  clearNotice();
                  router.push('/(auth)/register');
                }}
              />
            </View>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safeArea: {
    flex: 1,
    backgroundColor: Colors.bg,
  },
  flex: {
    flex: 1,
  },
  scrollContent: {
    flexGrow: 1,
    justifyContent: 'center',
    padding: Spacing.lg,
  },
  container: {
    width: '100%',
    maxWidth: 448,
    alignSelf: 'center',
    gap: Spacing.lg,
  },
  header: {
    gap: Spacing.xs,
  },
  brand: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  title: {
    color: Colors.text,
    fontSize: 28,
    lineHeight: 34,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  subtitle: {
    color: Colors.textMuted,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  form: {
    gap: Spacing.lg,
  },
  actions: {
    gap: Spacing.md,
    marginTop: Spacing.xs,
  },
  footer: {
    alignItems: 'center',
  },
});
