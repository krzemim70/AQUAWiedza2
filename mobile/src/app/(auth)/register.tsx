import { useRouter } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';
import { useState } from 'react';
import {
  KeyboardAvoidingView,
  Linking,
  Platform,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { SocialButtons } from '@/components/SocialButtons';
import {
  Banner,
  CheckboxField,
  LinkButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { ApiRequestError, getServicePageUrl } from '@/lib/api';
import { useSession } from '@/state/session';

async function openExternalDocument(slug: 'regulamin' | 'prywatnosc') {
  const url = getServicePageUrl(slug);
  if (Platform.OS === 'web') {
    await Linking.openURL(url);
    return;
  }
  await WebBrowser.openBrowserAsync(url);
}

export default function RegisterScreen() {
  const router = useRouter();
  const { state, register, enterGuestMode } = useSession();
  const minPasswordLength = state.bootstrap?.password_min_length ?? 8;

  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [passwordConfirmation, setPasswordConfirmation] = useState('');
  const [terms, setTerms] = useState(false);
  const [privacy, setPrivacy] = useState(false);
  const [adult, setAdult] = useState(false);
  const [newsletter, setNewsletter] = useState(false);

  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [registeredMessage, setRegisteredMessage] = useState<string | null>(null);

  function clearFieldError(field: string) {
    if (fieldErrors[field]) {
      setFieldErrors((prev) => {
        const next = { ...prev };
        delete next[field];
        return next;
      });
    }
  }

  async function handleSubmit() {
    setFormError(null);
    const errors: Record<string, string> = {};

    if (name.trim() === '') {
      errors.name = 'Podaj nazwę użytkownika.';
    }
    if (email.trim() === '') {
      errors.email = 'Podaj adres e-mail.';
    }
    if (password.length < minPasswordLength) {
      errors.password = `Hasło musi mieć co najmniej ${minPasswordLength} znaków.`;
    }
    if (password !== passwordConfirmation) {
      errors.password_confirmation = 'Hasła muszą być identyczne.';
    }
    if (!terms) {
      errors.terms = 'Wymagana jest akceptacja regulaminu.';
    }
    if (!privacy) {
      errors.privacy = 'Wymagane jest zapoznanie się z polityką prywatności.';
    }
    if (!adult) {
      errors.adult = 'Wymagane jest oświadczenie o pełnoletności.';
    }

    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setFieldErrors({});
    setSubmitting(true);
    try {
      const response = await register({
        name,
        email,
        password,
        password_confirmation: passwordConfirmation,
        terms,
        privacy,
        adult,
        newsletter,
      });
      setRegisteredMessage(
        response.message || 'Sprawdź skrzynkę i potwierdź adres e-mail, aby się zalogować.'
      );
    } catch (error) {
      if (error instanceof ApiRequestError) {
        const mapped: Record<string, string> = {};
        for (const [key, messages] of Object.entries(error.fieldErrors)) {
          if (messages[0]) {
            mapped[key] = messages[0];
          }
        }
        setFieldErrors(mapped);
        if (Object.keys(mapped).length === 0) {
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
    enterGuestMode();
    router.replace('/(tabs)/pulpit');
  }

  if (registeredMessage) {
    return (
      <SafeAreaView style={styles.safeArea}>
        <ScrollView contentContainerStyle={styles.scrollContent}>
          <View style={styles.container}>
            <View style={styles.successCard}>
              <Text style={styles.title}>Sprawdź skrzynkę e-mail</Text>
              <Banner variant="success" message={registeredMessage} />
              <Text style={styles.subtitle}>
                Po kliknięciu linku aktywacyjnego w wiadomości e-mail wróć do aplikacji i zaloguj
                się na swoje konto.
              </Text>
              <View style={styles.actions}>
                <PrimaryButton
                  label="Przejdź do logowania"
                  onPress={() => router.replace('/(auth)/login')}
                />
                <SecondaryButton label="Kontynuuj bez konta" onPress={handleContinueAsGuest} />
              </View>
            </View>
          </View>
        </ScrollView>
      </SafeAreaView>
    );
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
              <Text style={styles.title}>Załóż konto</Text>
              <Text style={styles.subtitle}>
                Bezpłatne konto Free pozwala zapisać zbiornik, pomiary i zapasy.
              </Text>
            </View>

            {formError ? <Banner variant="error" message={formError} /> : null}

            <View style={styles.form}>
              <TextField
                label="Nazwa"
                value={name}
                onChangeText={(value) => {
                  setName(value);
                  clearFieldError('name');
                }}
                placeholder="Twoje imię lub pseudonim"
                autoComplete="name"
                textContentType="name"
                error={fieldErrors.name}
              />

              <TextField
                label="Adres e-mail"
                value={email}
                onChangeText={(value) => {
                  setEmail(value);
                  clearFieldError('email');
                }}
                placeholder="jan@example.pl"
                keyboardType="email-address"
                autoCapitalize="none"
                autoComplete="email"
                textContentType="emailAddress"
                error={fieldErrors.email}
              />

              <TextField
                label="Hasło"
                value={password}
                onChangeText={(value) => {
                  setPassword(value);
                  clearFieldError('password');
                }}
                placeholder="Wpisz hasło"
                hint={`Minimum ${minPasswordLength} znaków`}
                secureTextEntry
                autoCapitalize="none"
                autoComplete="new-password"
                textContentType="newPassword"
                error={fieldErrors.password}
              />

              <TextField
                label="Powtórz hasło"
                value={passwordConfirmation}
                onChangeText={(value) => {
                  setPasswordConfirmation(value);
                  clearFieldError('password_confirmation');
                }}
                placeholder="Powtórz hasło"
                secureTextEntry
                autoCapitalize="none"
                textContentType="newPassword"
                error={fieldErrors.password_confirmation}
              />

              <View style={styles.consentsGroup}>
                <CheckboxField
                  checked={terms}
                  onToggle={() => {
                    setTerms((prev) => !prev);
                    clearFieldError('terms');
                  }}
                  label="Akceptuję Regulamin serwisu Aikwarium."
                  linkLabel="Przeczytaj regulamin"
                  onLinkPress={() => {
                    void openExternalDocument('regulamin');
                  }}
                  error={fieldErrors.terms}
                />

                <CheckboxField
                  checked={privacy}
                  onToggle={() => {
                    setPrivacy((prev) => !prev);
                    clearFieldError('privacy');
                  }}
                  label="Zapoznałem się z Polityką prywatności."
                  linkLabel="Przeczytaj politykę prywatności"
                  onLinkPress={() => {
                    void openExternalDocument('prywatnosc');
                  }}
                  error={fieldErrors.privacy}
                />

                <CheckboxField
                  checked={adult}
                  onToggle={() => {
                    setAdult((prev) => !prev);
                    clearFieldError('adult');
                  }}
                  label="Oświadczam, że mam ukończone 18 lat."
                  error={fieldErrors.adult}
                />

                <CheckboxField
                  checked={newsletter}
                  onToggle={() => setNewsletter((prev) => !prev)}
                  label="Chcę otrzymywać newsletter z nowościami Aikwarium (opcjonalnie)."
                />
              </View>

              <View style={styles.actions}>
                <PrimaryButton
                  label="Załóż konto"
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
                label="Masz już konto? Zaloguj się"
                onPress={() => router.replace('/(auth)/login')}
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
    padding: Spacing.lg,
    paddingBottom: Spacing.xxl,
  },
  container: {
    width: '100%',
    maxWidth: 448,
    alignSelf: 'center',
    gap: Spacing.lg,
  },
  header: {
    gap: Spacing.xs,
    marginTop: Spacing.sm,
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
  consentsGroup: {
    gap: Spacing.sm,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
  },
  actions: {
    gap: Spacing.md,
  },
  footer: {
    alignItems: 'center',
  },
  successCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.xl,
    gap: Spacing.lg,
    marginTop: Spacing.xl,
  },
});
