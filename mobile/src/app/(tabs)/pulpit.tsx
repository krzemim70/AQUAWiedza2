import { useFocusEffect, useRouter, type Href } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { MeasurementValuesGrid, WaterHintsSection } from '@/components/aquarium';
import {
  Banner,
  EmptyTabState,
  GuestAccountCard,
  PrimaryButton,
  SecondaryButton,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import {
  ApiRequestError,
  type ReminderOccurrenceItem,
  type TankSummary,
  type WaterHintsReport,
} from '@/lib/api';
import { mapTankSummaryView } from '@/lib/aquarium';
import { mapReminderOccurrenceView } from '@/lib/calendar';
import { formatDateOnlyIso } from '@/lib/supplies';
import { useSession } from '@/state/session';

export default function PulpitScreen() {
  const router = useRouter();
  const { isGuest, isAuthenticated, api, outbox, outboxRevision } = useSession();

  const [activeTank, setActiveTank] = useState<TankSummary | null>(null);
  const [waterHints, setWaterHints] = useState<WaterHintsReport | null>(null);
  const [upcomingReminders, setUpcomingReminders] = useState<ReminderOccurrenceItem[]>([]);
  const [pendingCount, setPendingCount] = useState(0);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);

  const refreshPending = useCallback(
    async (tankId?: number) => {
      const count = await outbox.getPendingCount(tankId);
      setPendingCount(count);
    },
    [outbox]
  );

  const loadDashboard = useCallback(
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
        const list = await api.getTanks();
        const firstTank = list.data[0] ?? null;
        setActiveTank(firstTank);

        if (firstTank) {
          await refreshPending(firstTank.id);
          const [hintsResult, remindersResult] = await Promise.allSettled([
            api.getWaterHints(firstTank.id),
            api.getReminders({ tankId: firstTank.id }),
          ]);

          if (hintsResult.status === 'fulfilled') {
            setWaterHints(hintsResult.value);
          } else if (
            hintsResult.reason instanceof ApiRequestError &&
            hintsResult.reason.status === 403
          ) {
            setWaterHints(null);
          } else {
            throw hintsResult.reason;
          }

          if (remindersResult.status === 'fulfilled') {
            setUpcomingReminders(remindersResult.value.data.slice(0, 3));
          } else {
            setUpcomingReminders([]);
          }
        } else {
          setWaterHints(null);
          setUpcomingReminders([]);
          await refreshPending(undefined);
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
    [api, isAuthenticated, refreshPending]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadDashboard(false);
      }
    }, [isAuthenticated, loadDashboard])
  );

  useEffect(() => {
    if (isAuthenticated) {
      void refreshPending(activeTank?.id);
    }
  }, [isAuthenticated, outboxRevision, activeTank?.id, refreshPending]);

  if (isGuest) {
    return (
      <ScrollView contentContainerStyle={styles.content}>
        <View style={styles.container}>
          <GuestAccountCard
            onRegister={() => router.push('/(auth)/register')}
            onLogin={() => router.push('/(auth)/login')}
          />

          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Dostępne bez konta</Text>
            <Text style={styles.mutedText}>
              Przeglądaj lokalny katalog gatunków, roślin i produktów oraz korzystaj z kalkulatorów
              objętości, obsady, dawkowania i CO2.
            </Text>
            <View style={styles.actionsBlock}>
              <SecondaryButton
                label="Otwórz katalog wiedzy"
                onPress={() => router.push('/catalog' as Href)}
              />
              <SecondaryButton
                label="Otwórz kalkulatory"
                onPress={() => router.push('/calculators' as Href)}
              />
            </View>
          </View>
        </View>
      </ScrollView>
    );
  }

  if (loading && !activeTank) {
    return (
      <ScrollView contentContainerStyle={styles.content}>
        <View style={styles.container}>
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie pulpitu…</Text>
          </View>
        </View>
      </ScrollView>
    );
  }

  if (!activeTank) {
    return (
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              void loadDashboard(true);
            }}
            tintColor={Colors.accent}
          />
        }>
        <View style={styles.container}>
          {loadError ? <Banner variant="error" message={loadError} /> : null}

          <EmptyTabState
            title="Dodaj swój zbiornik"
            description="Dodaj swoje akwarium w zakładce Zbiorniki, aby zapisywać pomiary wody i oglądać podpowiedzi oparte na bazie wiedzy.">
            <View style={styles.emptyAction}>
              <PrimaryButton
                label="Dodaj swój zbiornik"
                onPress={() => router.push('/(tabs)/zbiorniki')}
              />
              <SecondaryButton
                label="Zaplanuj nowe akwarium"
                onPress={() => router.push('/plans' as Href)}
              />
            </View>
          </EmptyTabState>
        </View>
      </ScrollView>
    );
  }

  const tankView = mapTankSummaryView(activeTank);
  const todayIso = formatDateOnlyIso(new Date());
  const mappedReminders = upcomingReminders.map((occ) =>
    mapReminderOccurrenceView(occ, { tankName: activeTank.name, todayIso })
  );

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadDashboard(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}

        {tankView.volumeLiters === null ? (
          <Banner
            variant="info"
            message="Uzupełnij wielkość zbiornika, aby włączyć porównania i prognozy dawek."
          />
        ) : null}

        {pendingCount > 0 ? (
          <Banner variant="warning" message={`Czeka na wysłanie: ${pendingCount}`} />
        ) : null}

        <View style={styles.card}>
          <Text style={styles.cardEyebrow}>Aktywny zbiornik</Text>
          <View style={styles.tankHeaderRow}>
            <Text style={styles.tankTitle}>{tankView.name}</Text>
            <Text style={styles.tankVolume}>{tankView.volumeLabel}</Text>
          </View>
          <Text style={styles.mutedText}>
            {tankView.typeLabel} | {tankView.sizeBandLabel}
          </Text>

          <View style={styles.actionsBlock}>
            <PrimaryButton
              label="Zapisz pomiar"
              onPress={() =>
                router.push({
                  pathname: '/tank/[id]/measure',
                  params: { id: String(activeTank.id) },
                })
              }
            />
            <SecondaryButton
              label="Szczegóły zbiornika"
              onPress={() =>
                router.push({
                  pathname: '/tank/[id]',
                  params: { id: String(activeTank.id) },
                })
              }
            />
          </View>
        </View>

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Ostatni pomiar</Text>
          {tankView.hasLatestMeasurement ? (
            <>
              <Text style={styles.measurementMeta}>Data: {tankView.latestMeasurementDate}</Text>
              {tankView.latestMethod ? (
                <Text style={styles.measurementMeta}>Metoda: {tankView.latestMethod}</Text>
              ) : null}
              <MeasurementValuesGrid readings={tankView.latestReadings} />
            </>
          ) : (
            <Text style={styles.mutedText}>
              Brak wcześniejszych pomiarów w tym zbiorniku. Wpisz pierwszy odczyt.
            </Text>
          )}
        </View>

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Podpowiedzi wody</Text>
          <WaterHintsSection report={waterHints} compact />
        </View>

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Najbliższe przypomnienia</Text>
          {mappedReminders.length === 0 ? (
            <Text style={styles.mutedText}>
              Brak zaplanowanych przypomnień w najbliższym czasie.
            </Text>
          ) : (
            <View style={styles.remindersList}>
              {mappedReminders.map((item) => (
                <View key={item.id} style={styles.reminderRow}>
                  <View style={styles.reminderMain}>
                    <Text style={styles.reminderTitle}>{item.title}</Text>
                    <Text style={styles.measurementMeta}>
                      {item.dueOnLabel} | {item.statusLabel}
                    </Text>
                  </View>
                </View>
              ))}
            </View>
          )}
          <SecondaryButton
            label="Otwórz kalendarz"
            onPress={() =>
              router.push({
                pathname: '/calendar',
                params: { tankId: String(activeTank.id) },
              } as Href)
            }
          />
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
  note: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
    marginTop: Spacing.xs,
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
  emptyAction: {
    marginTop: Spacing.sm,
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
  cardEyebrow: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  tankHeaderRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.md,
  },
  tankTitle: {
    flex: 1,
    color: Colors.text,
    fontSize: 20,
    lineHeight: 26,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  tankVolume: {
    color: Colors.accent,
    fontSize: 16,
    fontWeight: '600',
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
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  measurementMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  actionsBlock: {
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  remindersList: {
    gap: Spacing.sm,
  },
  reminderRow: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
  },
  reminderMain: {
    gap: 2,
  },
  reminderTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
});
