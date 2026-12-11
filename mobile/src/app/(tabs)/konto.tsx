import { useRouter, type Href } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Platform,
  RefreshControl,
  ScrollView,
  Share,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import {
  Banner,
  CheckboxField,
  DestructiveButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { ApiRequestError, type MobileDevice } from '@/lib/api';
import {
  formatPrivacyExportError,
  serializePrivacyExportJson,
} from '@/lib/commerce';
import { displayOrMissing, formatDateTimePl } from '@/lib/plan';
import { mapAccountLevel, PRO_BENEFITS, trialButtonLabel } from '@/lib/proLevel';
import { useSession } from '@/state/session';

function GuestAccountView() {
  const router = useRouter();

  return (
    <ScrollView contentContainerStyle={styles.content}>
      <View style={styles.container}>
        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Korzystasz z aplikacji jako gość</Text>
          <Text style={styles.description}>
            Zaloguj się lub załóż bezpłatne konto Free, aby zapisywać zbiorniki, pomiary wody i
            zarządzać zapasami na wszystkich urządzeniach.
          </Text>
          <View style={styles.stackActions}>
            <PrimaryButton
              label="Zaloguj się"
              onPress={() => router.push('/(auth)/login')}
            />
            <SecondaryButton
              label="Załóż konto"
              onPress={() => router.push('/(auth)/register')}
            />
          </View>
        </View>
      </View>
    </ScrollView>
  );
}

export default function KontoScreen() {
  const router = useRouter();
  const {
    state,
    isGuest,
    api,
    refreshUser,
    updateName,
    signOut,
    deleteAccount,
    startProTrial,
    cancelProTrial,
  } = useSession();
  const [trialBusy, setTrialBusy] = useState(false);
  const [confirmCancelTrial, setConfirmCancelTrial] = useState(false);
  const [trialError, setTrialError] = useState<string | null>(null);

  const [devices, setDevices] = useState<MobileDevice[]>([]);
  const [loadingData, setLoadingData] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [nameInput, setNameInput] = useState(state.user?.name ?? '');
  const [nameError, setNameError] = useState<string | null>(null);
  const [nameSuccess, setNameSuccess] = useState<string | null>(null);
  const [savingName, setSavingName] = useState(false);

  const [devicesFeedback, setDevicesFeedback] = useState<{
    variant: 'success' | 'error' | 'info';
    message: string;
  } | null>(null);
  const [confirmRevokeDeviceId, setConfirmRevokeDeviceId] = useState<number | null>(null);
  const [revokingDeviceId, setRevokingDeviceId] = useState<number | null>(null);
  const [confirmRevokeOthers, setConfirmRevokeOthers] = useState(false);
  const [revokingOthers, setRevokingOthers] = useState(false);

  const [loggingOut, setLoggingOut] = useState(false);

  const [exportingData, setExportingData] = useState(false);
  const [exportFeedback, setExportFeedback] = useState<{
    variant: 'success' | 'error' | 'info' | 'warning';
    message: string;
  } | null>(null);

  const [deleteOpen, setDeleteOpen] = useState(false);
  const [deletePassword, setDeletePassword] = useState('');
  const [deleteConfirmed, setDeleteConfirmed] = useState(false);
  const [deleteError, setDeleteError] = useState<string | null>(null);
  const [deletePasswordError, setDeletePasswordError] = useState<string | null>(null);
  const [deletingAccount, setDeletingAccount] = useState(false);

  const loadAccountData = useCallback(
    async (isRefresh = false) => {
      if (isGuest) {
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoadingData(true);
      }
      setLoadError(null);

      try {
        const [profile, deviceList] = await Promise.all([refreshUser(), api.getDevices()]);
        setNameInput(profile.name ?? '');
        setDevices(deviceList);
      } catch (error) {
        if (error instanceof ApiRequestError) {
          if (error.status !== 401 && error.code !== 'consents_required') {
            setLoadError(error.message);
          }
        } else {
          setLoadError('Brak połączenia');
        }
      } finally {
        setLoadingData(false);
        setRefreshing(false);
      }
    },
    [api, isGuest, refreshUser]
  );

  useEffect(() => {
    if (!isGuest && state.status === 'authenticated') {
      void loadAccountData(false);
    }
  }, [isGuest, state.status, loadAccountData]);

  useEffect(() => {
    if (state.user?.name && nameInput === '') {
      setNameInput(state.user.name);
    }
  }, [state.user?.name, nameInput]);

  if (isGuest) {
    return <GuestAccountView />;
  }

  const user = state.user;
  const level = mapAccountLevel(user);

  async function runTrial(action: () => Promise<void>) {
    setTrialBusy(true);
    setTrialError(null);
    try {
      await action();
      setConfirmCancelTrial(false);
    } catch (error) {
      setTrialError(error instanceof ApiRequestError ? error.message : 'Brak połączenia');
    } finally {
      setTrialBusy(false);
    }
  }

  async function handleSaveName() {
    setNameError(null);
    setNameSuccess(null);

    const trimmed = nameInput.trim();
    if (trimmed === '') {
      setNameError('Podaj nazwę konta.');
      return;
    }

    setSavingName(true);
    try {
      const updated = await updateName(trimmed);
      setNameInput(updated.name);
      setNameSuccess('Zapisano nową nazwę konta.');
    } catch (error) {
      if (error instanceof ApiRequestError) {
        setNameError(error.fieldErrors.name?.[0] ?? error.message);
      } else {
        setNameError('Brak połączenia');
      }
    } finally {
      setSavingName(false);
    }
  }

  async function handleRevokeDevice(deviceId: number) {
    setDevicesFeedback(null);
    setRevokingDeviceId(deviceId);
    try {
      await api.revokeDevice(deviceId);
      setDevices((prev) => prev.filter((item) => item.id !== deviceId));
      setConfirmRevokeDeviceId(null);
      setDevicesFeedback({
        variant: 'success',
        message: 'Wylogowano wybrane urządzenie.',
      });
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setDevicesFeedback({ variant: 'error', message });
    } finally {
      setRevokingDeviceId(null);
    }
  }

  async function handleRevokeOtherDevices() {
    setDevicesFeedback(null);
    setRevokingOthers(true);
    try {
      const result = await api.revokeOtherDevices();
      const refreshedDevices = await api.getDevices();
      setDevices(refreshedDevices);
      setConfirmRevokeOthers(false);
      setDevicesFeedback({
        variant: result.revoked_count > 0 ? 'success' : 'info',
        message:
          result.revoked_count > 0
            ? `Wylogowano inne urządzenia: ${result.revoked_count}.`
            : 'Brak innych zalogowanych urządzeń.',
      });
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setDevicesFeedback({ variant: 'error', message });
    } finally {
      setRevokingOthers(false);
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

  async function handleExportMyData() {
    setExportFeedback(null);
    setExportingData(true);
    try {
      const payload = await api.exportPrivacyData();
      const serialized = serializePrivacyExportJson(payload);

      if (Platform.OS === 'web') {
        setExportFeedback({
          variant: 'success',
          message: `Wygenerowano eksport danych konta (aikwarium-moje-dane.json, ${serialized.length} znaków).`,
        });
        return;
      }

      const shareResult = await Share.share({
        title: 'aikwarium-moje-dane.json',
        message: serialized,
      });
      if (shareResult.action === Share.dismissedAction) {
        setExportFeedback({
          variant: 'info',
          message: 'Dane konta zostały pobrane. Anulowano okno udostępniania.',
        });
      } else {
        setExportFeedback({
          variant: 'success',
          message: 'Pobrano i udostępniono eksport danych konta (aikwarium-moje-dane.json).',
        });
      }
    } catch (error) {
      if (
        error instanceof ApiRequestError &&
        (error.status === 401 || error.code === 'consents_required')
      ) {
        return;
      }
      const variant =
        error instanceof ApiRequestError && error.status === 429 ? 'warning' : 'error';
      setExportFeedback({
        variant,
        message: formatPrivacyExportError(error),
      });
    } finally {
      setExportingData(false);
    }
  }

  async function handleDeleteAccount() {
    setDeleteError(null);
    setDeletePasswordError(null);

    let hasError = false;
    if (deletePassword === '') {
      setDeletePasswordError('Podaj obecne hasło.');
      hasError = true;
    }
    if (!deleteConfirmed) {
      setDeleteError('Zaznacz potwierdzenie trwałego usunięcia konta.');
      hasError = true;
    }
    if (hasError) {
      return;
    }

    setDeletingAccount(true);
    try {
      await deleteAccount(deletePassword);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.fieldErrors.current_password?.[0]) {
          setDeletePasswordError(error.fieldErrors.current_password[0]);
        } else {
          setDeleteError(error.message);
        }
      } else {
        setDeleteError('Brak połączenia');
      }
    } finally {
      setDeletingAccount(false);
    }
  }

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      keyboardShouldPersistTaps="handled"
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadAccountData(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Zakupy i obserwacje</Text>
          <View style={styles.stackActions}>
            <PrimaryButton
              label="Koszyk"
              onPress={() => router.push('/cart' as Href)}
            />
            <SecondaryButton
              label="Moje zamówienia"
              onPress={() => router.push('/orders' as Href)}
            />
            <SecondaryButton
              label="Obserwowane (Daj znać)"
              onPress={() => router.push('/watches' as Href)}
            />
            <SecondaryButton
              label="Plany akwarium"
              onPress={() => router.push('/plans' as Href)}
            />
            <SecondaryButton
              label="Kalendarz przypomnień"
              onPress={() => router.push('/calendar' as Href)}
            />
            <SecondaryButton
              label="Preferencje powiadomień"
              onPress={() => router.push('/notifications' as Href)}
            />
          </View>
        </View>

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Dane konta</Text>

          <View style={styles.metaList}>
            <View style={styles.metaRow}>
              <Text style={styles.metaLabel}>Nazwa</Text>
              <Text style={styles.metaValue}>{displayOrMissing(user?.name)}</Text>
            </View>
            <View style={styles.metaRow}>
              <Text style={styles.metaLabel}>E-mail</Text>
              <Text style={styles.metaValue}>{displayOrMissing(user?.email)}</Text>
            </View>
            <View style={styles.metaRow}>
              <Text style={styles.metaLabel}>Plan</Text>
              <View style={styles.planBadge}>
                <Text style={styles.planBadgeText}>{level.label}</Text>
              </View>
            </View>
          </View>

          {level.detail ? <Text style={styles.description}>{level.detail}</Text> : null}
          {trialError ? <Banner variant="error" message={trialError} /> : null}
          {level.kind === 'free' && level.canStartTrial ? (
            <>
              <Text style={styles.description}>{'Pro daje: ' + PRO_BENEFITS.join(', ').toLowerCase() + '.'}</Text>
              <PrimaryButton
                label={trialButtonLabel(level.trialDays)}
                loading={trialBusy}
                onPress={() => {
                  void runTrial(startProTrial);
                }}
              />
            </>
          ) : null}
          {level.canCancelTrial ? (
            confirmCancelTrial ? (
              <View style={styles.confirmBox}>
                <Text style={styles.confirmText}>
                  Zrezygnować z okresu próbnego Pro? Plan Free wróci od razu, a okresu próbnego nie
                  da się wykorzystać ponownie. Twoje dane zostaną zachowane.
                </Text>
                <View style={styles.stackActions}>
                  <DestructiveButton
                    label="Tak, zrezygnuj z Pro"
                    loading={trialBusy}
                    onPress={() => {
                      void runTrial(cancelProTrial);
                    }}
                  />
                  <SecondaryButton label="Zostaję w Pro" onPress={() => setConfirmCancelTrial(false)} />
                </View>
              </View>
            ) : (
              <SecondaryButton label="Zrezygnuj z Pro" onPress={() => setConfirmCancelTrial(true)} />
            )
          ) : null}

          <View style={styles.divider} />

          <Text style={styles.subsectionTitle}>Zmiana nazwy</Text>
          {nameSuccess ? <Banner variant="success" message={nameSuccess} /> : null}

          <TextField
            label="Nowa nazwa"
            value={nameInput}
            onChangeText={(value) => {
              setNameInput(value);
              if (nameError) {
                setNameError(null);
              }
              if (nameSuccess) {
                setNameSuccess(null);
              }
            }}
            placeholder="Wpisz nazwę"
            error={nameError}
          />

          <PrimaryButton
            label="Zapisz nazwę"
            loading={savingName}
            onPress={() => {
              void handleSaveName();
            }}
          />
        </View>

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Zalogowane urządzenia</Text>
          {devicesFeedback ? (
            <Banner variant={devicesFeedback.variant} message={devicesFeedback.message} />
          ) : null}

          {loadingData && devices.length === 0 ? (
            <View style={styles.loadingRow}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.description}>Wczytywanie urządzeń…</Text>
            </View>
          ) : devices.length === 0 ? (
            <Text style={styles.description}>brak danych</Text>
          ) : (
            <View style={styles.devicesList}>
              {devices.map((device) => (
                <View key={device.id} style={styles.deviceItem}>
                  <View style={styles.deviceHeader}>
                    <Text style={styles.deviceName}>{displayOrMissing(device.name)}</Text>
                    {device.is_current ? (
                      <View style={styles.currentBadge}>
                        <Text style={styles.currentBadgeText}>Bieżące</Text>
                      </View>
                    ) : null}
                  </View>

                  <Text style={styles.deviceMeta}>
                    Ostatnia aktywność: {formatDateTimePl(device.last_used_at)}
                  </Text>
                  <Text style={styles.deviceMeta}>
                    Dodano: {formatDateTimePl(device.created_at)}
                  </Text>

                  {!device.is_current ? (
                    confirmRevokeDeviceId === device.id ? (
                      <View style={styles.inlineConfirmRow}>
                        <View style={styles.flexButton}>
                          <DestructiveButton
                            label="Potwierdź usunięcie"
                            loading={revokingDeviceId === device.id}
                            onPress={() => {
                              void handleRevokeDevice(device.id);
                            }}
                          />
                        </View>
                        <View style={styles.flexButton}>
                          <SecondaryButton
                            label="Anuluj"
                            onPress={() => setConfirmRevokeDeviceId(null)}
                          />
                        </View>
                      </View>
                    ) : (
                      <View style={styles.deviceActionRow}>
                        <SecondaryButton
                          label="Usuń urządzenie"
                          onPress={() => setConfirmRevokeDeviceId(device.id)}
                        />
                      </View>
                    )
                  ) : null}
                </View>
              ))}
            </View>
          )}

          {confirmRevokeOthers ? (
            <View style={styles.confirmBox}>
              <Text style={styles.confirmText}>
                Wylogować wszystkie inne urządzenia poza bieżącym?
              </Text>
              <View style={styles.stackActions}>
                <DestructiveButton
                  label="Potwierdź wylogowanie innych"
                  loading={revokingOthers}
                  onPress={() => {
                    void handleRevokeOtherDevices();
                  }}
                />
                <SecondaryButton
                  label="Anuluj"
                  onPress={() => setConfirmRevokeOthers(false)}
                />
              </View>
            </View>
          ) : (
            <SecondaryButton
              label="Wyloguj inne urządzenia"
              onPress={() => {
                setDevicesFeedback(null);
                setConfirmRevokeOthers(true);
              }}
            />
          )}
        </View>

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Sesja i prywatność</Text>
          {exportFeedback ? (
            <Banner variant={exportFeedback.variant} message={exportFeedback.message} />
          ) : null}

          <SecondaryButton
            label="Pobierz moje dane"
            loading={exportingData}
            onPress={() => {
              void handleExportMyData();
            }}
          />

          <SecondaryButton
            label="Wyloguj"
            loading={loggingOut}
            onPress={() => {
              void handleLogout();
            }}
          />

          <View style={styles.divider} />

          {!deleteOpen ? (
            <DestructiveButton
              label="Usuń konto"
              variant="outline"
              onPress={() => {
                setDeleteOpen(true);
                setDeleteError(null);
                setDeletePasswordError(null);
              }}
            />
          ) : (
            <View style={styles.deleteSection}>
              <Text style={styles.subsectionTitle}>Usuń konto</Text>
              <Banner
                variant="warning"
                message="Usunięcie konta jest nieodwracalne. Zapisane zbiorniki, pomiary, zapasy i tokeny urządzeń zostaną trwale usunięte."
              />

              {deleteError ? <Banner variant="error" message={deleteError} /> : null}

              <TextField
                label="Obecne hasło"
                value={deletePassword}
                onChangeText={(value) => {
                  setDeletePassword(value);
                  if (deletePasswordError) {
                    setDeletePasswordError(null);
                  }
                }}
                placeholder="Wpisz obecne hasło"
                secureTextEntry
                autoCapitalize="none"
                textContentType="password"
                error={deletePasswordError}
              />

              <CheckboxField
                checked={deleteConfirmed}
                onToggle={() => {
                  setDeleteConfirmed((prev) => !prev);
                  if (deleteError) {
                    setDeleteError(null);
                  }
                }}
                label="Potwierdzam, że chcę trwale usunąć swoje konto."
              />

              <View style={styles.stackActions}>
                <DestructiveButton
                  label="Potwierdź usunięcie konta"
                  loading={deletingAccount}
                  onPress={() => {
                    void handleDeleteAccount();
                  }}
                />
                <SecondaryButton
                  label="Anuluj"
                  onPress={() => {
                    setDeleteOpen(false);
                    setDeletePassword('');
                    setDeleteConfirmed(false);
                    setDeleteError(null);
                    setDeletePasswordError(null);
                  }}
                />
              </View>
            </View>
          )}
        </View>
      </View>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  content: {
    flexGrow: 1,
    padding: Spacing.lg,
    paddingBottom: Spacing.xxl,
  },
  container: {
    width: '100%',
    maxWidth: 640,
    alignSelf: 'center',
    gap: Spacing.lg,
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
  subsectionTitle: {
    color: Colors.text,
    fontSize: 16,
    lineHeight: 22,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  description: {
    color: Colors.textMuted,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  metaList: {
    gap: Spacing.sm,
  },
  metaRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.md,
    minHeight: 32,
  },
  metaLabel: {
    color: Colors.textMuted,
    fontSize: 14,
    fontFamily: FontFamily,
  },
  metaValue: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '500',
    textAlign: 'right',
    flexShrink: 1,
    fontFamily: FontFamily,
  },
  planBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: Spacing.xs,
    paddingHorizontal: Spacing.sm,
  },
  planBadgeText: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  divider: {
    height: 1,
    backgroundColor: Colors.border,
    marginVertical: Spacing.xs,
  },
  loadingRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  devicesList: {
    gap: Spacing.md,
  },
  deviceItem: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  deviceHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  deviceName: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    flexShrink: 1,
    fontFamily: FontFamily,
  },
  currentBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 2,
    paddingHorizontal: Spacing.sm,
  },
  currentBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  deviceMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  deviceActionRow: {
    marginTop: Spacing.sm,
  },
  inlineConfirmRow: {
    flexDirection: 'row',
    gap: Spacing.sm,
    marginTop: Spacing.sm,
  },
  flexButton: {
    flex: 1,
  },
  confirmBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.md,
  },
  confirmText: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  stackActions: {
    gap: Spacing.md,
  },
  deleteSection: {
    gap: Spacing.md,
  },
});
