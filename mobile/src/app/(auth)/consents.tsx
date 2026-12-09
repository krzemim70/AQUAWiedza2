import * as WebBrowser from 'expo-web-browser';
import { useState } from 'react';
import { Linking, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { Banner, CheckboxField, PrimaryButton, SecondaryButton } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { ApiRequestError, getServicePageUrl } from '@/lib/api';
import { displayOrMissing } from '@/lib/plan';
import { useSession } from '@/state/session';

async function openExternalDocument(slug: 'regulamin' | 'prywatnosc') {
  const url = getServicePageUrl(slug);
  if (Platform.OS === 'web') {
    await Linking.openURL(url);
    return;
  }
  await WebBrowser.openBrowserAsync(url);
}

export default function ConsentsScreen() {
  const { state, acceptConsents, signOut } = useSession();

  const [terms, setTerms] = useState(false);
  const [privacy, setPrivacy] = useState(false);
  const [adult, setAdult] = useState(false);
  const [newsletter, setNewsletter] = useState(false);

  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);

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
      await acceptConsents({ terms, privacy, adult, newsletter });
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

  async function handleLogout() {
    setLoggingOut(true);
    try {
      await signOut();
    } finally {
      setLoggingOut(false);
    }
  }

  const versionLabel = displayOrMissing(
    state.requiredConsentVersion ?? state.bootstrap?.consents.version
  );

  return (
    <SafeAreaView style={styles.safeArea}>
      <ScrollView contentContainerStyle={styles.scrollContent}>
        <View style={styles.container}>
          <View style={styles.header}>
            <Text style={styles.brand}>Aikwarium</Text>
            <Text style={styles.title}>Zaktualizuj zgody</Text>
            <Text style={styles.subtitle}>
              Zmieniła się wersja regulaminu lub polityki prywatności. Zaakceptuj aktualne
              dokumenty, aby dalej korzystać z konta.
            </Text>
            <Text style={styles.version}>Wersja dokumentów: {versionLabel}</Text>
          </View>

          {formError ? <Banner variant="error" message={formError} /> : null}

          <View style={styles.consentsGroup}>
            <CheckboxField
              checked={terms}
              onToggle={() => {
                setTerms((prev) => !prev);
                clearFieldError('terms');
              }}
              label="Akceptuję aktualny Regulamin serwisu Aikwarium."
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
              label="Zapoznałem się z aktualną Polityką prywatności."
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
              label="Akceptuję i kontynuuję"
              loading={submitting}
              onPress={() => {
                void handleSubmit();
              }}
            />
            <SecondaryButton
              label="Wyloguj się"
              loading={loggingOut}
              onPress={() => {
                void handleLogout();
              }}
            />
          </View>
        </View>
      </ScrollView>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safeArea: {
    flex: 1,
    backgroundColor: Colors.bg,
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
  version: {
    color: Colors.text,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
    marginTop: Spacing.xs,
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
});
