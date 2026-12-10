import { useFocusEffect, useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useCallback, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup } from '@/components/aquarium';
import { ManualSupplyForm, SupplyCard } from '@/components/supplies';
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
  type SuppliesListMeta,
  type SupplyEventKindValue,
  type SupplyItem,
  type TankSummary,
} from '@/lib/api';
import type { SupplyEventOutboxItem } from '@/lib/outbox';
import { formatDateTimePl } from '@/lib/plan';
import { useSession } from '@/state/session';

const ALL_TANKS_FILTER = 0;

export default function ZapasyScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ notice?: string | string[] }>();
  const rawNotice = Array.isArray(params.notice) ? params.notice[0] : params.notice;

  const { isGuest, isAuthenticated, api, outbox, outboxRevision, flushOutbox } = useSession();

  const [supplies, setSupplies] = useState<SupplyItem[]>([]);
  const [meta, setMeta] = useState<SuppliesListMeta | null>(null);
  const [tanks, setTanks] = useState<TankSummary[]>([]);
  const [selectedTankFilter, setSelectedTankFilter] = useState<number>(ALL_TANKS_FILTER);

  const [outboxEvents, setOutboxEvents] = useState<SupplyEventOutboxItem[]>([]);
  const [flushing, setFlushing] = useState(false);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<{
    variant: 'success' | 'info' | 'error';
    message: string;
  } | null>(null);

  const [busyBySupply, setBusyBySupply] = useState<
    Record<number, 'use' | 'restock' | 'reminder' | 'archive' | null>
  >({});
  const [manualFormOpen, setManualFormOpen] = useState(false);

  useEffect(() => {
    if (typeof rawNotice === 'string' && rawNotice.trim() !== '') {
      setActionNotice({ variant: 'success', message: rawNotice.trim() });
    }
  }, [rawNotice]);

  const loadOutboxEvents = useCallback(async () => {
    const items = await outbox.getSupplyEventItems();
    setOutboxEvents(items);
  }, [outbox]);

  const loadSupplies = useCallback(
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
        const [suppliesResponse, tanksResponse] = await Promise.all([
          api.getSupplies(),
          api.getTanks(),
        ]);
        setSupplies(suppliesResponse.data);
        setMeta(suppliesResponse.meta);
        setTanks(tanksResponse.data);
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
        void loadSupplies(false);
        void loadOutboxEvents();
      }
    }, [isAuthenticated, loadSupplies, loadOutboxEvents])
  );

  const hadPendingRef = useRef(false);
  useEffect(() => {
    if (!isAuthenticated) {
      return;
    }
    void (async () => {
      await loadOutboxEvents();
      const pendingCount = await outbox.getPendingSupplyEventCount();
      if (hadPendingRef.current && pendingCount === 0) {
        void loadSupplies(true);
      }
      hadPendingRef.current = pendingCount > 0;
    })();
  }, [isAuthenticated, outboxRevision, loadOutboxEvents, outbox, loadSupplies]);

  async function handleManualFlush() {
    setFlushing(true);
    try {
      const result = await flushOutbox();
      await loadOutboxEvents();
      if (result.sent > 0) {
        await loadSupplies(true);
      }
    } finally {
      setFlushing(false);
    }
  }

  async function handleRecordSupplyEvent(supply: SupplyItem, kind: SupplyEventKindValue) {
    setActionNotice(null);
    setBusyBySupply((prev) => ({ ...prev, [supply.id]: kind }));
    try {
      const queued = await outbox.enqueueSupplyEvent(supply.id, supply.tank_id, {
        kind,
        supplyName: supply.name,
      });

      await flushOutbox();
      const remaining = await outbox.getSupplyEventItems(supply.id);
      const entry = remaining.find((item) => item.idempotencyKey === queued.idempotencyKey);

      if (!entry) {
        setActionNotice({
          variant: 'success',
          message:
            kind === 'use'
              ? 'Zapisano użycie dawki.'
              : 'Otwarto nowe opakowanie i zaktualizowano zapas.',
        });
        await loadSupplies(true);
        return;
      }

      if (entry.status === 'rejected') {
        setActionNotice({
          variant: 'error',
          message: entry.lastError ?? 'Serwer odrzucił zdarzenie zapasu.',
        });
        return;
      }

      setActionNotice({
        variant: 'info',
        message: 'Zdarzenie zapisane lokalnie. Czeka na wysłanie po odzyskaniu połączenia.',
      });
    } catch (error) {
      setActionNotice({
        variant: 'error',
        message: error instanceof Error ? error.message : 'Nie udało się zapisać zdarzenia.',
      });
    } finally {
      setBusyBySupply((prev) => ({ ...prev, [supply.id]: null }));
    }
  }

  async function handleSaveManualReminder(supply: SupplyItem, dateIso: string | null) {
    setBusyBySupply((prev) => ({ ...prev, [supply.id]: 'reminder' }));
    try {
      const updated = await api.updateSupply(supply.id, {
        manual_reminder_on: dateIso,
      });
      setSupplies((prev) => prev.map((item) => (item.id === updated.id ? updated : item)));
      setActionNotice({
        variant: 'success',
        message: dateIso
          ? 'Zapisano ręczny termin przypomnienia.'
          : 'Usunięto ręczny termin przypomnienia.',
      });
    } finally {
      setBusyBySupply((prev) => ({ ...prev, [supply.id]: null }));
    }
  }

  async function handleArchiveSupply(supply: SupplyItem) {
    setActionNotice(null);
    setBusyBySupply((prev) => ({ ...prev, [supply.id]: 'archive' }));
    try {
      await api.archiveSupply(supply.id);
      setSupplies((prev) => prev.filter((item) => item.id !== supply.id));
      setActionNotice({
        variant: 'success',
        message: 'Zapas został zarchiwizowany.',
      });
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          setActionNotice({ variant: 'error', message: error.message });
        }
      } else {
        setActionNotice({ variant: 'error', message: 'Brak połączenia' });
      }
    } finally {
      setBusyBySupply((prev) => ({ ...prev, [supply.id]: null }));
    }
  }

  if (isGuest) {
    return (
      <ScrollView contentContainerStyle={styles.content}>
        <View style={styles.container}>
          <PrimaryButton label="Skanuj produkt" onPress={() => router.push('/scanner' as Href)} />

          <GuestAccountCard
            onRegister={() => router.push('/(auth)/register')}
            onLogin={() => router.push('/(auth)/login')}
          />

          <EmptyTabState
            title="Moje zapasy"
            description="Brak zapisanych zapasów. Zeskanuj pokarm, nawóz lub uzdatniacz, aby sprawdzić dawkowanie z bazy wiedzy i oferty zakupu."
          />
        </View>
      </ScrollView>
    );
  }

  const pendingEvents = outboxEvents.filter((item) => item.status === 'pending');
  const rejectedEvents = outboxEvents.filter((item) => item.status === 'rejected');
  const pendingBySupply: Record<number, number> = {};
  for (const event of pendingEvents) {
    pendingBySupply[event.supplyId] = (pendingBySupply[event.supplyId] ?? 0) + 1;
  }

  const visibleSupplies =
    selectedTankFilter === ALL_TANKS_FILTER
      ? supplies
      : supplies.filter((item) => item.tank_id === selectedTankFilter);

  const tankFilterOptions = [
    { value: ALL_TANKS_FILTER, label: 'Wszystkie' },
    ...tanks.map((tank) => ({ value: tank.id, label: tank.name })),
  ];

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      keyboardShouldPersistTaps="handled"
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadSupplies(true);
            void loadOutboxEvents();
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        <PrimaryButton label="Skanuj produkt" onPress={() => router.push('/scanner' as Href)} />

        {actionNotice ? (
          <Banner variant={actionNotice.variant} message={actionNotice.message} />
        ) : null}

        {loadError ? <Banner variant="error" message={loadError} /> : null}

        {pendingEvents.length > 0 ? (
          <View style={styles.outboxCard}>
            <Banner variant="warning" message={`Czeka na wysłanie: ${pendingEvents.length}`} />
            <SecondaryButton
              label="Wyślij teraz"
              loading={flushing}
              onPress={() => {
                void handleManualFlush();
              }}
            />
          </View>
        ) : null}

        {rejectedEvents.map((item) => {
          const actionLabel =
            item.payload.kind === 'use' ? 'Zastosowałem' : 'Otwórz nowe opakowanie';
          const namePart = item.supplyName ? ` (${item.supplyName})` : '';
          return (
            <View key={item.idempotencyKey} style={styles.outboxCard}>
              <Banner
                variant="error"
                message={`Zdarzenie „${actionLabel}”${namePart} z ${formatDateTimePl(
                  item.occurredAt
                )} zostało odrzucone: ${item.lastError ?? 'błąd walidacji danych.'}`}
              />
              <SecondaryButton
                label="Usuń z kolejki"
                onPress={() => {
                  void outbox.dismissItem(item.idempotencyKey);
                }}
              />
            </View>
          );
        })}

        {tanks.length > 1 ? (
          <ChoiceChipGroup
            options={tankFilterOptions}
            selected={selectedTankFilter}
            onSelect={setSelectedTankFilter}
          />
        ) : null}

        {loading && supplies.length === 0 ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie zapasów…</Text>
          </View>
        ) : null}

        {!loading && visibleSupplies.length === 0 ? (
          <EmptyTabState
            title="Moje zapasy"
            description="Brak zapisanych zapasów. Zeskanuj pokarm, nawóz lub uzdatniacz.">
            {!manualFormOpen ? (
              <View style={styles.emptySecondaryAction}>
                <SecondaryButton
                  label="Dodaj zapas ręcznie"
                  onPress={() => setManualFormOpen(true)}
                />
              </View>
            ) : null}
          </EmptyTabState>
        ) : null}

        {visibleSupplies.map((supply) => (
          <SupplyCard
            key={supply.id}
            supply={supply}
            pendingCount={pendingBySupply[supply.id] ?? 0}
            busyAction={busyBySupply[supply.id] ?? null}
            onRecordUse={(item) => {
              void handleRecordSupplyEvent(item, 'use');
            }}
            onRecordRestock={(item) => {
              void handleRecordSupplyEvent(item, 'restock');
            }}
            onSaveManualReminder={handleSaveManualReminder}
            onArchive={(item) => {
              void handleArchiveSupply(item);
            }}
            onOpenTank={(tankId) =>
              router.push({
                pathname: '/tank/[id]',
                params: { id: String(tankId) },
              })
            }
          />
        ))}

        {manualFormOpen ? (
          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Dodaj zapas ręcznie</Text>
            <ManualSupplyForm
              tanks={tanks}
              initialTankId={
                selectedTankFilter !== ALL_TANKS_FILTER ? selectedTankFilter : tanks[0]?.id ?? null
              }
              submitLabel="Dodaj do moich zapasów"
              onSaved={() => {
                setManualFormOpen(false);
                setActionNotice({
                  variant: 'success',
                  message: 'Dodano produkt do moich zapasów.',
                });
                void loadSupplies(true);
              }}
              onCancel={() => setManualFormOpen(false)}
              onOpenTanks={() => router.push('/(tabs)/zbiorniki')}
            />
          </View>
        ) : supplies.length > 0 ? (
          <SecondaryButton label="Dodaj zapas ręcznie" onPress={() => setManualFormOpen(true)} />
        ) : null}

        {meta && meta.limit_per_tank > 0 && supplies.length > 0 ? (
          <Text style={styles.limitFootNote}>
            Limit aktywnych pozycji na zbiornik w Twoim planie: {meta.limit_per_tank}.
          </Text>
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
  outboxCard: {
    gap: Spacing.sm,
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
  emptySecondaryAction: {
    marginTop: Spacing.sm,
  },
  limitFootNote: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    textAlign: 'center',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
});
