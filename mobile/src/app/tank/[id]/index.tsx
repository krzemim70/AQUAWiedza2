import { Stack, useFocusEffect, useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import {
  ChoiceChipGroup,
  MeasurementValuesGrid,
  ParameterTrendCard,
  ProPlanCard,
  WaterHintsSection,
} from '@/components/aquarium';
import { Banner, PrimaryButton, SecondaryButton } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import {
  ApiRequestError,
  type MeasurementItem,
  type MeasurementsListMeta,
  type MeasurementTrendsReport,
  type TankDetail,
  type WaterHintsReport,
} from '@/lib/api';
import {
  extractMeasurementReadings,
  formatMethodLabelOrNull,
  mapTankDetailView,
} from '@/lib/aquarium';
import type { OutboxItem } from '@/lib/outbox';
import { formatDateTimePl } from '@/lib/plan';
import { useSession } from '@/state/session';

const DEFAULT_TREND_WINDOWS = [7, 30, 90] as const;

export default function TankDetailScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ id?: string | string[]; notice?: string }>();
  const rawId = Array.isArray(params.id) ? params.id[0] : params.id;
  const tankId = rawId ? Number.parseInt(rawId, 10) : Number.NaN;
  const isValidId = Number.isInteger(tankId) && tankId > 0;

  const { api, outbox, outboxRevision, flushOutbox, isAuthenticated } = useSession();

  const [detail, setDetail] = useState<TankDetail | null>(null);
  const [waterHints, setWaterHints] = useState<WaterHintsReport | null>(null);
  const [measurements, setMeasurements] = useState<MeasurementItem[]>([]);
  const [measurementsMeta, setMeasurementsMeta] = useState<MeasurementsListMeta | null>(null);

  const [selectedDays, setSelectedDays] = useState<number>(30);
  const selectedDaysRef = useRef<number>(30);
  const [trendsReport, setTrendsReport] = useState<MeasurementTrendsReport | null>(null);
  const [trendsLocked, setTrendsLocked] = useState(false);
  const [trendsLoading, setTrendsLoading] = useState(false);
  const [trendsError, setTrendsError] = useState<string | null>(null);

  const [outboxItems, setOutboxItems] = useState<OutboxItem[]>([]);
  const [flushing, setFlushing] = useState(false);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);

  const loadOutboxForTank = useCallback(async () => {
    if (!isValidId) {
      return;
    }
    const items = await outbox.getItemsForTank(tankId);
    setOutboxItems(items);
  }, [isValidId, outbox, tankId]);

  const loadTrends = useCallback(
    async (days: number) => {
      if (!isValidId || !isAuthenticated) {
        return;
      }
      setTrendsLoading(true);
      setTrendsError(null);
      try {
        const report = await api.getTrends(tankId, days);
        setTrendsLocked(false);
        setTrendsReport(report);
      } catch (error) {
        if (error instanceof ApiRequestError) {
          if (error.status === 403) {
            setTrendsLocked(true);
            setTrendsReport(null);
          } else if (error.status !== 401 && error.code !== 'consents_required') {
            setTrendsError(error.message);
          }
        } else {
          setTrendsError('Brak połączenia');
        }
      } finally {
        setTrendsLoading(false);
      }
    },
    [api, isAuthenticated, isValidId, tankId]
  );

  const loadAll = useCallback(
    async (isRefresh = false, days?: number) => {
      if (!isValidId || !isAuthenticated) {
        setLoading(false);
        return;
      }
      const targetDays = days ?? selectedDaysRef.current;
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const tankData = await api.getTank(tankId);
        setDetail(tankData);

        const [hintsResult, measurementsResult] = await Promise.allSettled([
          api.getWaterHints(tankId),
          api.getTankMeasurements(tankId),
        ]);

        if (hintsResult.status === 'fulfilled') {
          setWaterHints(hintsResult.value);
        } else if (
          hintsResult.reason instanceof ApiRequestError &&
          hintsResult.reason.status === 403
        ) {
          setWaterHints(null);
        }

        if (measurementsResult.status === 'fulfilled') {
          setMeasurements(measurementsResult.value.data);
          setMeasurementsMeta(measurementsResult.value.meta);
        }

        await loadTrends(targetDays);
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
    [api, isAuthenticated, isValidId, loadTrends, tankId]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated && isValidId) {
        void loadAll(false);
        void loadOutboxForTank();
      }
    }, [isAuthenticated, isValidId, loadAll, loadOutboxForTank])
  );

  const hadPendingRef = useRef(false);
  useEffect(() => {
    void (async () => {
      await loadOutboxForTank();
      const pending = await outbox.getPendingCount(tankId);
      if (hadPendingRef.current && pending === 0) {
        void loadAll(true);
      }
      hadPendingRef.current = pending > 0;
    })();
  }, [outboxRevision, loadOutboxForTank, outbox, tankId, loadAll]);

  async function handleSelectTrendDays(days: number) {
    selectedDaysRef.current = days;
    setSelectedDays(days);
    await loadTrends(days);
  }

  async function handleManualFlush() {
    setFlushing(true);
    try {
      const result = await flushOutbox();
      await loadOutboxForTank();
      if (result.sent > 0) {
        await loadAll(true, selectedDays);
      }
    } finally {
      setFlushing(false);
    }
  }

  if (!isValidId) {
    return (
      <View style={styles.centered}>
        <Banner variant="error" message="Nieprawidłowy identyfikator zbiornika." />
      </View>
    );
  }

  const pendingItems = outboxItems.filter((item) => item.status === 'pending');
  const rejectedItems = outboxItems.filter((item) => item.status === 'rejected');
  const view = detail ? mapTankDetailView(detail) : null;
  const availableWindows = trendsReport?.available_windows?.length
    ? trendsReport.available_windows
    : [...DEFAULT_TREND_WINDOWS];
  const windowOptions = availableWindows.map((days) => ({
    value: days,
    label: `${days} dni`,
  }));

  const latestWarnings =
    waterHints &&
    detail?.latest_measurement &&
    waterHints.measurement.id === detail.latest_measurement.id
      ? waterHints.measurement.warnings
      : measurements[0] &&
          detail?.latest_measurement &&
          measurements[0].id === detail.latest_measurement.id
        ? measurements[0].warnings
        : [];

  return (
    <>
      <Stack.Screen options={{ title: view?.name ?? 'Zbiornik' }} />
      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              void loadAll(true, selectedDays);
              void loadOutboxForTank();
            }}
            tintColor={Colors.accent}
          />
        }>
        <View style={styles.container}>
          {params.notice ? <Banner variant="success" message={params.notice} /> : null}
          {loadError ? <Banner variant="error" message={loadError} /> : null}

          {pendingItems.length > 0 ? (
            <View style={styles.outboxCard}>
              <Banner
                variant="warning"
                message={`Czeka na wysłanie: ${pendingItems.length}`}
              />
              <SecondaryButton
                label="Wyślij teraz"
                loading={flushing}
                onPress={() => {
                  void handleManualFlush();
                }}
              />
            </View>
          ) : null}

          {rejectedItems.map((item) => (
            <View key={item.idempotencyKey} style={styles.outboxCard}>
              <Banner
                variant="error"
                message={`Pomiar z ${formatDateTimePl(item.measuredAt)} został odrzucony: ${
                  item.lastError ?? 'błąd walidacji danych.'
                }`}
              />
              <SecondaryButton
                label="Usuń z kolejki"
                onPress={() => {
                  void outbox.dismissItem(item.idempotencyKey);
                }}
              />
            </View>
          ))}

          {loading && !view ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wczytywanie danych zbiornika…</Text>
            </View>
          ) : null}

          {view ? (
            <>
              <View style={styles.card}>
                <Text style={styles.tankTitle}>{view.name}</Text>
                <Text style={styles.mutedText}>{view.typeLabel}</Text>

                <View style={styles.metaList}>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Litraż</Text>
                    <Text style={styles.metaValueTabular}>{view.volumeLabel}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Pasmo wielkości</Text>
                    <Text style={styles.metaValue}>{view.sizeBandLabel}</Text>
                  </View>
                </View>

                {view.volumeLiters === null ? (
                  <Banner
                    variant="info"
                    message="Uzupełnij wielkość zbiornika, aby włączyć porównania i prognozy dawek."
                  />
                ) : null}

                {view.notes ? <Text style={styles.notesText}>{view.notes}</Text> : null}

                {view.readOnly ? (
                  <Banner
                    variant="info"
                    message={view.readOnlyMessage ?? 'Ten zbiornik jest tylko do odczytu na koncie Free.'}
                  />
                ) : (
                <View style={styles.primaryActionWrap}>
                  <PrimaryButton
                    label="Zapisz pomiar"
                    onPress={() =>
                      router.push({
                        pathname: '/tank/[id]/measure',
                        params: { id: String(tankId) },
                      })
                    }
                  />
                </View>
                )}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Ostatni pomiar</Text>
                {view.hasLatestMeasurement ? (
                  <>
                    <Text style={styles.measurementMeta}>
                      Data: {view.latestMeasurementDate}
                    </Text>
                    {view.latestMethod ? (
                      <Text style={styles.measurementMeta}>Metoda: {view.latestMethod}</Text>
                    ) : null}
                    <MeasurementValuesGrid readings={view.latestReadings} />
                    {latestWarnings.map((warning, idx) => (
                      <Banner key={`latest-warn-${idx}`} variant="warning" message={warning} />
                    ))}
                  </>
                ) : (
                  <Text style={styles.mutedText}>
                    Brak wcześniejszych pomiarów w tym zbiorniku. Wpisz pierwszy odczyt.
                  </Text>
                )}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Podpowiedzi wody</Text>
                <WaterHintsSection report={waterHints} />
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Kalendarz i dziennik</Text>
                <Text style={styles.mutedText}>
                  Planuj badania wody i prace przy akwarium oraz prowadź dziennik tego zbiornika.
                </Text>
                <View style={styles.stackActions}>
                  <SecondaryButton
                    label="Kalendarz i przypomnienia"
                    onPress={() =>
                      router.push({
                        pathname: '/calendar',
                        params: { tankId: String(tankId) },
                      } as Href)
                    }
                  />
                  <SecondaryButton
                    label="Dziennik zbiornika"
                    onPress={() =>
                      router.push({
                        pathname: '/tank/[id]/journal',
                        params: { id: String(tankId) },
                      } as Href)
                    }
                  />
                </View>
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Obsada</Text>
                {view.livestock.length === 0 ? (
                  <Text style={styles.mutedText}>
                    Brak zapisanej obsady. Dobierz gatunki z Asystenta.
                  </Text>
                ) : (
                  <View style={styles.itemList}>
                    {view.livestock.map((item) => (
                      <View key={item.id} style={styles.listRow}>
                        <View style={styles.listRowMain}>
                          <Text style={styles.listRowTitle}>{item.name}</Text>
                          <Text style={styles.listRowSub}>{item.areaLabel}</Text>
                        </View>
                        <Text style={styles.listRowQty}>{item.quantity} szt.</Text>
                      </View>
                    ))}
                  </View>
                )}
                <SecondaryButton
                  label="Sprawdź zgodność w Doradcy"
                  onPress={() =>
                    router.push({
                      pathname: '/advisor',
                      params: { tankId: String(tankId) },
                    } as Href)
                  }
                />
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Wyposażenie</Text>
                {view.equipment.length === 0 ? (
                  <Text style={styles.mutedText}>Brak zapisanego wyposażenia.</Text>
                ) : (
                  <View style={styles.itemList}>
                    {view.equipment.map((item) => (
                      <View key={item.id} style={styles.listRow}>
                        <View style={styles.listRowMain}>
                          <Text style={styles.listRowTitle}>{item.name}</Text>
                          {item.installedOn ? (
                            <Text style={styles.listRowSub}>Zamontowano: {item.installedOn}</Text>
                          ) : null}
                        </View>
                        <Text style={styles.listRowQty}>{item.quantity} szt.</Text>
                      </View>
                    ))}
                  </View>
                )}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Historia pomiarów</Text>
                {measurements.length === 0 ? (
                  <Text style={styles.mutedText}>
                    Brak wcześniejszych pomiarów w tym zbiorniku. Wpisz pierwszy odczyt.
                  </Text>
                ) : (
                  <View style={styles.historyList}>
                    {measurements.map((entry) => {
                      const readings = extractMeasurementReadings(entry.values);
                      const methodLabel = formatMethodLabelOrNull(entry.method);
                      return (
                        <View key={entry.id} style={styles.historyItem}>
                          <Text style={styles.measurementMeta}>
                            Data: {formatDateTimePl(entry.measured_at)}
                          </Text>
                          {methodLabel ? (
                            <Text style={styles.measurementMeta}>Metoda: {methodLabel}</Text>
                          ) : null}
                          <MeasurementValuesGrid readings={readings} />
                          {entry.warnings.map((warning, idx) => (
                            <Text key={`m-${entry.id}-w-${idx}`} style={styles.warningInline}>
                              {warning}
                            </Text>
                          ))}
                        </View>
                      );
                    })}
                  </View>
                )}

                {measurementsMeta && !measurementsMeta.full_history ? (
                  <Text style={styles.mutedText}>
                    W planie Free widoczne są ostatnie {measurementsMeta.limit} pomiary. Pełna
                    historia jest dostępna w planie Pro.
                  </Text>
                ) : null}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Trendy pomiarów</Text>
                {trendsLocked ? (
                  <ProPlanCard
                    title="Trendy pomiarów w planie Pro"
                    description="Śledź zmiany parametrów wody w oknach 7, 30 i 90 dni, z tabelą odczytów i oznaczeniem mieszania metod testów. Dostępne w planie Pro."
                  />
                ) : (
                  <>
                    <ChoiceChipGroup
                      options={windowOptions}
                      selected={selectedDays}
                      onSelect={(days) => {
                        void handleSelectTrendDays(days);
                      }}
                    />

                    {trendsError ? <Banner variant="error" message={trendsError} /> : null}

                    {trendsLoading ? (
                      <View style={styles.loadingRow}>
                        <ActivityIndicator size="small" color={Colors.accent} />
                        <Text style={styles.mutedText}>Wczytywanie trendów…</Text>
                      </View>
                    ) : !trendsReport || trendsReport.trends.length === 0 ? (
                      <Text style={styles.mutedText}>Dodaj pomiary, aby śledzić zmiany.</Text>
                    ) : (
                      <View style={styles.trendsList}>
                        {trendsReport.trends.map((trendItem) => (
                          <ParameterTrendCard key={trendItem.parameter} item={trendItem} />
                        ))}
                      </View>
                    )}
                  </>
                )}
              </View>
            </>
          ) : null}
        </View>
      </ScrollView>
    </>
  );
}

const styles = StyleSheet.create({
  centered: {
    flex: 1,
    padding: Spacing.lg,
    justifyContent: 'center',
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
  loadingRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  outboxCard: {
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
  tankTitle: {
    color: Colors.text,
    fontSize: 22,
    lineHeight: 28,
    fontWeight: '600',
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
  notesText: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  metaList: {
    gap: Spacing.xs,
  },
  metaRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    minHeight: 28,
    gap: Spacing.md,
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
  metaValueTabular: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    textAlign: 'right',
    fontFamily: FontFamily,
  },
  primaryActionWrap: {
    marginTop: Spacing.xs,
  },
  stackActions: {
    gap: Spacing.sm,
  },
  measurementMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  itemList: {
    gap: Spacing.sm,
  },
  listRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.md,
    paddingVertical: Spacing.xs,
    borderBottomWidth: 1,
    borderBottomColor: Colors.border,
  },
  listRowMain: {
    flex: 1,
    gap: 2,
  },
  listRowTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  listRowSub: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  listRowQty: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  historyList: {
    gap: Spacing.md,
  },
  historyItem: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  warningInline: {
    color: Colors.warning,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  trendsList: {
    gap: Spacing.md,
  },
});
