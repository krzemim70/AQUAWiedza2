import { useFocusEffect } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Platform,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Switch,
  Text,
  View,
} from 'react-native';

import {
  Banner,
  DestructiveButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import { ApiRequestError, type MobilePushDeviceItem } from '@/lib/api';
import {
  buildNotificationPreferencesPatch,
  isValidTimeHHMM,
  mapNotificationPreferencesView,
  validateDailyLimitInput,
  type NotificationCategoryView,
  type NotificationPreferencesView,
} from '@/lib/notifications';
import { displayOrMissing, formatDateTimePl } from '@/lib/plan';
import { useSession } from '@/state/session';

export default function NotificationPreferencesScreen() {
  const { api, isAuthenticated, registerPushForFirstReminder } = useSession();

  const [prefsView, setPrefsView] = useState<NotificationPreferencesView | null>(null);
  const [categories, setCategories] = useState<NotificationCategoryView[]>([]);
  const [quietEnabled, setQuietEnabled] = useState(true);
  const [quietStart, setQuietStart] = useState('');
  const [quietEnd, setQuietEnd] = useState('');
  const [dailyLimitText, setDailyLimitText] = useState('');

  const [pushDevices, setPushDevices] = useState<MobilePushDeviceItem[]>([]);
  const [pushDevicesUnavailable, setPushDevicesUnavailable] = useState<string | null>(null);
  const [registeringPush, setRegisteringPush] = useState(false);
  const [pushFeedback, setPushFeedback] = useState<{
    variant: 'success' | 'info' | 'warning' | 'error';
    message: string;
  } | null>(null);
  const [removingDeviceId, setRemovingDeviceId] = useState<number | null>(null);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const [saveNotice, setSaveNotice] = useState<{
    variant: 'success' | 'error';
    message: string;
  } | null>(null);

  const [quietStartError, setQuietStartError] = useState<string | null>(null);
  const [quietEndError, setQuietEndError] = useState<string | null>(null);
  const [dailyLimitError, setDailyLimitError] = useState<string | null>(null);

  const applyView = useCallback((view: NotificationPreferencesView) => {
    setPrefsView(view);
    setCategories(view.categories);
    setQuietEnabled(view.quietHoursEnabled);
    setQuietStart(view.quietHoursStart === 'brak danych' ? '' : view.quietHoursStart);
    setQuietEnd(view.quietHoursEnd === 'brak danych' ? '' : view.quietHoursEnd);
    setDailyLimitText(String(view.dailyLimit));
  }, []);

  const loadAll = useCallback(
    async (isRefresh = false) => {
      if (!isAuthenticated) {
        setLoading(false);
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const [prefsResult, devicesResult] = await Promise.allSettled([
          api.getNotificationPreferences(),
          api.getPushDevices({ skipLimitHandler: true }),
        ]);

        if (prefsResult.status === 'fulfilled') {
          applyView(mapNotificationPreferencesView(prefsResult.value));
        } else {
          const err = prefsResult.reason;
          if (err instanceof ApiRequestError) {
            if (err.status !== 401 && err.code !== 'consents_required') {
              setLoadError(err.message);
            }
          } else {
            setLoadError('Brak połączenia');
          }
        }

        if (devicesResult.status === 'fulfilled') {
          setPushDevices(devicesResult.value);
          setPushDevicesUnavailable(null);
        } else if (
          devicesResult.reason instanceof ApiRequestError &&
          devicesResult.reason.status === 403
        ) {
          setPushDevices([]);
          setPushDevicesUnavailable(devicesResult.reason.message);
        }
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [api, applyView, isAuthenticated]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadAll(false);
      }
    }, [isAuthenticated, loadAll])
  );

  function toggleCategoryChannel(code: string, channel: 'email' | 'push', nextValue: boolean) {
    setSaveNotice(null);
    setCategories((prev) =>
      prev.map((item) => {
        if (item.code !== code) {
          return item;
        }
        if (channel === 'email' && item.transactional) {
          return item;
        }
        return { ...item, [channel]: nextValue };
      })
    );
  }

  async function handleSavePreferences() {
    if (!prefsView) {
      return;
    }
    setSaveNotice(null);
    setQuietStartError(null);
    setQuietEndError(null);
    setDailyLimitError(null);

    let hasError = false;
    if (!isValidTimeHHMM(quietStart)) {
      setQuietStartError('Podaj godzinę początku ciszy nocnej w formacie GG:MM.');
      hasError = true;
    }
    if (!isValidTimeHHMM(quietEnd)) {
      setQuietEndError('Podaj godzinę końca ciszy nocnej w formacie GG:MM.');
      hasError = true;
    }
    const limitCheck = validateDailyLimitInput(dailyLimitText, prefsView.maxDailyLimit);
    if (!limitCheck.ok) {
      setDailyLimitError(limitCheck.error);
      hasError = true;
    }
    if (hasError || !limitCheck.ok) {
      return;
    }

    setSaving(true);
    try {
      const payload = buildNotificationPreferencesPatch({
        categories,
        quietHoursEnabled: quietEnabled,
        quietHoursStart: quietStart,
        quietHoursEnd: quietEnd,
        dailyLimit: limitCheck.value,
      });
      const updated = await api.updateNotificationPreferences(payload);
      applyView(mapNotificationPreferencesView(updated));
      setSaveNotice({
        variant: 'success',
        message: 'Zapisano preferencje powiadomień.',
      });
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          setQuietStartError(
            error.fieldErrors.quiet_hours_start?.[0] ??
              error.fieldErrors['quiet_hours.start']?.[0] ??
              null
          );
          setQuietEndError(
            error.fieldErrors.quiet_hours_end?.[0] ??
              error.fieldErrors['quiet_hours.end']?.[0] ??
              null
          );
          setDailyLimitError(error.fieldErrors.daily_limit?.[0] ?? null);
          setSaveNotice({ variant: 'error', message: error.message });
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setSaveNotice({ variant: 'error', message: error.message });
        }
      } else {
        setSaveNotice({ variant: 'error', message: 'Brak połączenia' });
      }
    } finally {
      setSaving(false);
    }
  }

  async function handleEnablePushOnDevice() {
    setPushFeedback(null);
    setRegisteringPush(true);
    try {
      const result = await registerPushForFirstReminder({ forcePrompt: true });
      if (result.status === 'registered' || result.status === 'already_registered') {
        setPushFeedback({
          variant: 'success',
          message: 'Powiadomienia push są zarejestrowane dla tego urządzenia.',
        });
        await loadAll(true);
      } else if (result.status === 'permission_denied') {
        setPushFeedback({
          variant: 'warning',
          message:
            'Brak zgody systemowej na powiadomienia. Włącz ją w ustawieniach systemu telefonu.',
        });
      } else if (result.status === 'unsupported') {
        setPushFeedback({
          variant: 'info',
          message: 'Powiadomienia push działają na fizycznym telefonie z iOS lub Androidem.',
        });
      } else if (result.status === 'invalid_token') {
        setPushFeedback({
          variant: 'error',
          message: 'Nie udało się pobrać poprawnego tokenu Expo Push.',
        });
      } else if (result.status === 'error') {
        setPushFeedback({
          variant: 'error',
          message: result.message,
        });
      }
    } finally {
      setRegisteringPush(false);
    }
  }

  async function handleRemovePushDevice(deviceId: number) {
    setPushFeedback(null);
    setRemovingDeviceId(deviceId);
    try {
      await api.unregisterPushDevice(deviceId);
      setPushDevices((prev) => prev.filter((item) => item.id !== deviceId));
      setPushFeedback({
        variant: 'success',
        message: 'Wyrejestrowano urządzenie push.',
      });
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setPushFeedback({ variant: 'error', message });
    } finally {
      setRemovingDeviceId(null);
    }
  }

  return (
    <KeyboardAvoidingView
      style={styles.flex}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView
        contentContainerStyle={styles.content}
        keyboardShouldPersistTaps="handled"
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              void loadAll(true);
            }}
            tintColor={Colors.accent}
          />
        }>
        <View style={styles.container}>
          {loadError ? <Banner variant="error" message={loadError} /> : null}
          {saveNotice ? (
            <Banner variant={saveNotice.variant} message={saveNotice.message} />
          ) : null}

          {loading && !prefsView ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wczytywanie preferencji powiadomień…</Text>
            </View>
          ) : null}

          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Powiadomienia push na urządzeniu</Text>
            {pushFeedback ? (
              <Banner variant={pushFeedback.variant} message={pushFeedback.message} />
            ) : null}

            {pushDevicesUnavailable ? (
              <Text style={styles.mutedText}>{pushDevicesUnavailable}</Text>
            ) : (
              <>
                <SecondaryButton
                  label="Włącz push na tym urządzeniu"
                  loading={registeringPush}
                  onPress={() => {
                    void handleEnablePushOnDevice();
                  }}
                />

                {pushDevices.length === 0 ? (
                  <Text style={styles.mutedText}>
                    Brak zarejestrowanych urządzeń push dla tego konta.
                  </Text>
                ) : (
                  <View style={styles.devicesList}>
                    {pushDevices.map((device) => (
                      <View key={device.id} style={styles.deviceItem}>
                        <Text style={styles.deviceName}>
                          {displayOrMissing(device.device_name)}
                        </Text>
                        <Text style={styles.deviceMeta}>
                          Platforma: {displayOrMissing(device.platform)} | Ostatnie użycie:{' '}
                          {formatDateTimePl(device.last_used_at)}
                        </Text>
                        <DestructiveButton
                          label="Wyrejestruj urządzenie"
                          variant="outline"
                          loading={removingDeviceId === device.id}
                          onPress={() => {
                            void handleRemovePushDevice(device.id);
                          }}
                        />
                      </View>
                    ))}
                  </View>
                )}
              </>
            )}
          </View>

          {prefsView ? (
            <>
              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Kategorie powiadomień</Text>
                <View style={styles.categoriesList}>
                  {categories.map((cat) => (
                    <View key={cat.code} style={styles.categoryItem}>
                      <Text style={styles.categoryTitle}>{cat.label}</Text>
                      {cat.transactional ? (
                        <Text style={styles.mutedText}>
                          Powiadomienia transakcyjne (e-mail jest zawsze włączony).
                        </Text>
                      ) : null}
                      {cat.requiresMarketingConsent ? (
                        <Text style={styles.mutedText}>
                          {cat.marketingConsentGranted
                            ? 'Zgoda marketingowa jest aktywna.'
                            : 'Włączenie e-maila zapisze osobną zgodę marketingową.'}
                        </Text>
                      ) : null}

                      <View style={styles.toggleRow}>
                        <Text style={styles.toggleLabel}>E-mail</Text>
                        <Switch
                          value={cat.email}
                          disabled={cat.transactional}
                          onValueChange={(val) => toggleCategoryChannel(cat.code, 'email', val)}
                          accessibilityLabel={`${cat.label}, e-mail`}
                          trackColor={{ false: Colors.border, true: Colors.accent }}
                        />
                      </View>

                      <View style={styles.toggleRow}>
                        <Text style={styles.toggleLabel}>Push</Text>
                        <Switch
                          value={cat.push}
                          onValueChange={(val) => toggleCategoryChannel(cat.code, 'push', val)}
                          accessibilityLabel={`${cat.label}, push`}
                          trackColor={{ false: Colors.border, true: Colors.accent }}
                        />
                      </View>
                    </View>
                  ))}
                </View>
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Cisza nocna</Text>
                <Text style={styles.mutedText}>Strefa czasowa: {prefsView.timezone}</Text>

                <View style={styles.toggleRow}>
                  <Text style={styles.toggleLabel}>Włącz ciszę nocną</Text>
                  <Switch
                    value={quietEnabled}
                    onValueChange={(val) => {
                      setQuietEnabled(val);
                      setSaveNotice(null);
                    }}
                    accessibilityLabel="Włącz ciszę nocną"
                    trackColor={{ false: Colors.border, true: Colors.accent }}
                  />
                </View>

                <TextField
                  label="Początek ciszy nocnej (GG:MM)"
                  value={quietStart}
                  onChangeText={(val) => {
                    setQuietStart(val);
                    if (quietStartError) {
                      setQuietStartError(null);
                    }
                  }}
                  placeholder="np. 22:00"
                  autoCapitalize="none"
                  error={quietStartError}
                />

                <TextField
                  label="Koniec ciszy nocnej (GG:MM)"
                  value={quietEnd}
                  onChangeText={(val) => {
                    setQuietEnd(val);
                    if (quietEndError) {
                      setQuietEndError(null);
                    }
                  }}
                  placeholder="np. 08:00"
                  autoCapitalize="none"
                  error={quietEndError}
                />
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Dzienny limit powiadomień</Text>
                <TextField
                  label="Maksymalna liczba nietransakcyjnych powiadomień dziennie"
                  value={dailyLimitText}
                  onChangeText={(val) => {
                    setDailyLimitText(val);
                    if (dailyLimitError) {
                      setDailyLimitError(null);
                    }
                  }}
                  placeholder={String(prefsView.defaultDailyLimit)}
                  hint={`Zakres z ustawień: od 0 do ${prefsView.maxDailyLimit} (domyślnie: ${prefsView.defaultDailyLimit}). Puste pole przywraca wartość domyślną.`}
                  keyboardType="number-pad"
                  error={dailyLimitError}
                />
              </View>

              <PrimaryButton
                label="Zapisz preferencje"
                loading={saving}
                onPress={() => {
                  void handleSavePreferences();
                }}
              />
            </>
          ) : null}
        </View>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  flex: {
    flex: 1,
  },
  content: {
    flexGrow: 1,
    padding: Spacing.lg,
    paddingBottom: Spacing.xxl,
  },
  container: {
    width: '100%',
    maxWidth: 640,
    alignSelf: 'center',
    gap: Spacing.md,
  },
  loadingCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  card: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  sectionTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  devicesList: {
    gap: Spacing.sm,
  },
  deviceItem: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  deviceName: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  deviceMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
    marginBottom: Spacing.xs,
  },
  categoriesList: {
    gap: Spacing.md,
  },
  categoryItem: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  categoryTitle: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 21,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  toggleRow: {
    minHeight: TouchTarget.min,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.md,
  },
  toggleLabel: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
});
