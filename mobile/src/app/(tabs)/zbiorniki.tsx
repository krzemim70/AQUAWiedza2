import { useFocusEffect, useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup, MeasurementValuesGrid, ProPlanCard } from '@/components/aquarium';
import {
  Banner,
  EmptyTabState,
  GuestAccountCard,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type TankSummary,
  type TanksListMeta,
  type TankTypeValue,
} from '@/lib/api';
import {
  mapTankSummaryView,
  parseVolumeLiters,
  TANK_TYPES,
} from '@/lib/aquarium';
import { useSession } from '@/state/session';

const TANK_TYPE_OPTIONS = TANK_TYPES.map((type) => ({
  value: type,
  label: type,
}));

export default function ZbiornikiScreen() {
  const router = useRouter();
  const { isGuest, isAuthenticated, api, outbox, outboxRevision } = useSession();

  const [tanks, setTanks] = useState<TankSummary[]>([]);
  const [meta, setMeta] = useState<TanksListMeta | null>(null);
  const [pendingByTank, setPendingByTank] = useState<Record<number, number>>({});
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [formOpen, setFormOpen] = useState(false);
  const [nameInput, setNameInput] = useState('');
  const [typeInput, setTypeInput] = useState<TankTypeValue>(TANK_TYPES[0]);
  const [volumeInput, setVolumeInput] = useState('');
  const [nameError, setNameError] = useState<string | null>(null);
  const [typeError, setTypeError] = useState<string | null>(null);
  const [volumeError, setVolumeError] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [limitApiMessage, setLimitApiMessage] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const loadPendingCounts = useCallback(async () => {
    const items = await outbox.getAllItems();
    const counts: Record<number, number> = {};
    for (const item of items) {
      if (item.status === 'pending') {
        counts[item.tankId] = (counts[item.tankId] ?? 0) + 1;
      }
    }
    setPendingByTank(counts);
  }, [outbox]);

  const loadTanks = useCallback(
    async (isRefresh = false) => {
      if (!isAuthenticated) {
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const response = await api.getTanks();
        setTanks(response.data);
        setMeta(response.meta);
        if (response.meta.can_add) {
          setLimitApiMessage(null);
        }
      } catch (error) {
        if (error instanceof ApiRequestError) {
          if (error.status !== 401 && error.code !== 'consents_required') {
            setLoadError(error.message);
          }
        } else {
          setLoadError('Brak połączenia');
        }
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [api, isAuthenticated]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadTanks(false);
        void loadPendingCounts();
      }
    }, [isAuthenticated, loadTanks, loadPendingCounts])
  );

  useEffect(() => {
    if (isAuthenticated) {
      void loadPendingCounts();
    }
  }, [isAuthenticated, outboxRevision, loadPendingCounts]);

  if (isGuest) {
    return (
      <ScrollView contentContainerStyle={styles.content}>
        <View style={styles.container}>
          <GuestAccountCard
            onRegister={() => router.push('/(auth)/register')}
            onLogin={() => router.push('/(auth)/login')}
          />

          <EmptyTabState
            title="Twoje zbiorniki"
            description="Brak zapisanej obsady i zbiorników. W tym miejscu dodasz akwarium, sprawdzisz zgodność gatunków z dowodem z bazy wiedzy oraz zapiszesz pomiary wody."
          />
        </View>
      </ScrollView>
    );
  }

  const limitReached = (meta !== null && !meta.can_add) || limitApiMessage !== null;
  const shouldShowForm = !limitReached && (formOpen || (!loading && tanks.length === 0));

  async function handleCreateTank() {
    setNameError(null);
    setTypeError(null);
    setVolumeError(null);
    setSubmitError(null);
    setSuccessMessage(null);

    const trimmedName = nameInput.trim();
    const volumeParsed = parseVolumeLiters(volumeInput);

    let hasError = false;
    if (trimmedName === '') {
      setNameError('Podaj nazwę zbiornika.');
      hasError = true;
    } else if (trimmedName.length > 100) {
      setNameError('Nazwa zbiornika może mieć maksymalnie 100 znaków.');
      hasError = true;
    }
    if (!volumeParsed.ok) {
      setVolumeError(volumeParsed.error);
      hasError = true;
    }
    if (hasError || !volumeParsed.ok) {
      return;
    }

    setSaving(true);
    try {
      const created = await api.createTank({
        name: trimmedName,
        type: typeInput,
        volume_liters: volumeParsed.value,
      });
      setNameInput('');
      setVolumeInput('');
      setTypeInput(TANK_TYPES[0]);
      setFormOpen(false);
      setLimitApiMessage(null);
      setSuccessMessage(`Dodano zbiornik „${created.name}”.`);
      await loadTanks(false);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 403 && error.code === 'tank_limit') {
          setLimitApiMessage(error.message);
          setFormOpen(false);
          setMeta((prev) => (prev ? { ...prev, can_add: false } : prev));
        } else if (error.status === 422) {
          setNameError(error.fieldErrors.name?.[0] ?? null);
          setTypeError(error.fieldErrors.type?.[0] ?? null);
          setVolumeError(error.fieldErrors.volume_liters?.[0] ?? null);
          if (
            !error.fieldErrors.name &&
            !error.fieldErrors.type &&
            !error.fieldErrors.volume_liters
          ) {
            setSubmitError(error.message);
          }
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setSubmitError(error.message);
        }
      } else {
        setSubmitError('Brak połączenia');
      }
    } finally {
      setSaving(false);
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
            void loadTanks(true);
            void loadPendingCounts();
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}
        {successMessage ? <Banner variant="success" message={successMessage} /> : null}

        {loading && tanks.length === 0 ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie zbiorników…</Text>
          </View>
        ) : null}

        {!loading && tanks.length === 0 ? (
          <EmptyTabState
            title="Dodaj swój zbiornik"
            description="Wpisz nazwę, typ i litraż akwarium. Po zapisaniu możesz od razu dodać pierwszy pomiar wody."
          />
        ) : null}

        {tanks.map((tank) => {
          const view = mapTankSummaryView(tank);
          const pendingCount = pendingByTank[tank.id] ?? 0;

          return (
            <Pressable
              key={tank.id}
              accessibilityRole="button"
              accessibilityLabel={`Otwórz zbiornik ${view.name}`}
              onPress={() =>
                router.push({
                  pathname: '/tank/[id]',
                  params: { id: String(tank.id) },
                })
              }
              style={({ pressed }) => [styles.tankCard, pressed && styles.tankCardPressed]}>
              <View style={styles.tankCardHeader}>
                <Text style={styles.tankName}>{view.name}</Text>
                <Text style={styles.tankVolume}>{view.volumeLabel}</Text>
              </View>

              <Text style={styles.tankMeta}>
                {view.typeLabel} | {view.sizeBandLabel}
              </Text>

              {pendingCount > 0 ? (
                <View style={styles.pendingPill}>
                  <Text style={styles.pendingPillText}>Czeka na wysłanie: {pendingCount}</Text>
                </View>
              ) : null}

              <View style={styles.divider} />

              {view.hasLatestMeasurement ? (
                <View style={styles.latestSection}>
                  <Text style={styles.latestLabel}>
                    Ostatni pomiar: {view.latestMeasurementDate}
                  </Text>
                  <MeasurementValuesGrid readings={view.latestReadings} />
                </View>
              ) : (
                <Text style={styles.mutedText}>
                  Brak wcześniejszych pomiarów w tym zbiorniku.
                </Text>
              )}
            </Pressable>
          );
        })}

        {shouldShowForm ? (
          <View style={styles.card}>
            <Text style={styles.sectionTitle}>
              {tanks.length === 0 ? 'Nowy zbiornik' : 'Dodaj zbiornik'}
            </Text>

            {submitError ? <Banner variant="error" message={submitError} /> : null}

            <TextField
              label="Nazwa zbiornika"
              value={nameInput}
              onChangeText={(value) => {
                setNameInput(value);
                if (nameError) {
                  setNameError(null);
                }
              }}
              placeholder="np. Salon 120 l"
              error={nameError}
            />

            <View style={styles.fieldBlock}>
              <Text style={styles.fieldLabel}>Typ akwarium</Text>
              <ChoiceChipGroup
                options={TANK_TYPE_OPTIONS}
                selected={typeInput}
                onSelect={(value) => {
                  setTypeInput(value);
                  if (typeError) {
                    setTypeError(null);
                  }
                }}
              />
              {typeError ? <Text style={styles.inlineError}>{typeError}</Text> : null}
            </View>

            <TextField
              label="Litraż (l)"
              value={volumeInput}
              onChangeText={(value) => {
                setVolumeInput(value);
                if (volumeError) {
                  setVolumeError(null);
                }
              }}
              placeholder="np. 120"
              keyboardType="number-pad"
              error={volumeError}
            />

            <View style={styles.stackActions}>
              <PrimaryButton
                label="Dodaj zbiornik"
                loading={saving}
                onPress={() => {
                  void handleCreateTank();
                }}
              />
              {tanks.length > 0 ? (
                <SecondaryButton
                  label="Anuluj"
                  onPress={() => {
                    setFormOpen(false);
                    setSubmitError(null);
                    setNameError(null);
                    setTypeError(null);
                    setVolumeError(null);
                  }}
                />
              ) : null}
            </View>
          </View>
        ) : null}

        {!shouldShowForm && !limitReached && !loading ? (
          <PrimaryButton
            label="Dodaj zbiornik"
            onPress={() => {
              setSuccessMessage(null);
              setSubmitError(null);
              setFormOpen(true);
            }}
          />
        ) : null}

        {limitReached ? (
          <View style={styles.limitSection}>
            {limitApiMessage ? <Banner variant="warning" message={limitApiMessage} /> : null}
            <ProPlanCard
              title="Więcej zbiorników w planie Pro"
              description={
                meta?.tank_limit !== null && meta?.tank_limit !== undefined
                  ? `W obecnym planie limit wynosi ${meta.tank_limit} zbiornik. Plan Pro pozwala prowadzić wiele zbiorników oraz daje dostęp do pełnej historii i trendów pomiarów.`
                  : 'Osiągnięto limit zbiorników dla bieżącego planu. Plan Pro pozwala prowadzić wiele zbiorników oraz daje dostęp do pełnej historii i trendów pomiarów.'
              }
            />
          </View>
        ) : null}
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
  tankCard: {
    minHeight: TouchTarget.min,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.sm,
  },
  tankCardPressed: {
    backgroundColor: Colors.surfaceSubtle,
  },
  tankCardHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.md,
  },
  tankName: {
    flex: 1,
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  tankVolume: {
    color: Colors.accent,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  tankMeta: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  pendingPill: {
    alignSelf: 'flex-start',
    backgroundColor: Colors.warningBg,
    borderWidth: 1,
    borderColor: Colors.warningBorder,
    borderRadius: Radius.control,
    paddingVertical: Spacing.xs,
    paddingHorizontal: Spacing.sm,
  },
  pendingPillText: {
    color: Colors.warning,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  divider: {
    height: 1,
    backgroundColor: Colors.border,
    marginVertical: Spacing.xs,
  },
  latestSection: {
    gap: Spacing.sm,
  },
  latestLabel: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  sectionTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  fieldBlock: {
    gap: Spacing.xs,
  },
  fieldLabel: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  inlineError: {
    color: Colors.danger,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  stackActions: {
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  limitSection: {
    gap: Spacing.md,
  },
});
