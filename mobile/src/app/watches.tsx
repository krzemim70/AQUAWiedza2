import { useFocusEffect, useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ProPlanCard } from '@/components/aquarium';
import {
  Banner,
  DestructiveButton,
  EmptyTabState,
  PrimaryButton,
  SecondaryButton,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import {
  ApiRequestError,
  type WatchesListMeta,
  type WatchItem,
} from '@/lib/api';
import { mapWatchStatusLabel } from '@/lib/commerce';
import { mapCatalogAreaLabel } from '@/lib/knowledgeBundle';
import { displayOrMissing, formatDateTimePl } from '@/lib/plan';
import { useSession } from '@/state/session';

export default function WatchesScreen() {
  const router = useRouter();
  const { api, isAuthenticated } = useSession();

  const [watches, setWatches] = useState<WatchItem[]>([]);
  const [meta, setMeta] = useState<WatchesListMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    variant: 'success' | 'error';
    message: string;
  } | null>(null);
  const [removingId, setRemovingId] = useState<number | null>(null);

  const loadWatches = useCallback(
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
        const response = await api.getWatches();
        setWatches(response.data);
        setMeta(response.meta);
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
        void loadWatches(false);
      }
    }, [isAuthenticated, loadWatches])
  );

  async function handleRemoveWatch(watch: WatchItem) {
    setNotice(null);
    setRemovingId(watch.id);
    try {
      await api.removeWatch(watch.id);
      setWatches((prev) => prev.filter((item) => item.id !== watch.id));
      setNotice({
        variant: 'success',
        message: `Usunięto obserwację: ${displayOrMissing(watch.name)}.`,
      });
      await loadWatches(true);
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setRemovingId(null);
    }
  }

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadWatches(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}
        {notice ? <Banner variant={notice.variant} message={notice.message} /> : null}

        {meta ? (
          <View style={styles.limitCard}>
            <Text style={styles.limitText}>
              Aktywne obserwacje: {meta.pending_count} / {meta.limit}
            </Text>
            {!meta.can_add ? (
              <ProPlanCard
                title="Osiągnięto limit obserwacji"
                description={`W obecnym planie limit aktywnych obserwacji wynosi ${meta.limit}. Usuń niepotrzebną pozycję lub skorzystaj z planu Pro z większym limitem obserwacji.`}
              />
            ) : null}
          </View>
        ) : null}

        {loading && watches.length === 0 ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie obserwowanych rekordów…</Text>
          </View>
        ) : null}

        {!loading && watches.length === 0 ? (
          <EmptyTabState
            title="Brak obserwowanych rekordów"
            description="Otwórz kartę dowolnego gatunku, rośliny lub produktu w katalogu i włącz powiadomienie „Daj znać, gdy będzie dostępne”.">
            <View style={styles.emptyAction}>
              <PrimaryButton
                label="Przejdź do katalogu"
                onPress={() => router.push('/catalog' as Href)}
              />
            </View>
          </EmptyTabState>
        ) : null}

        {watches.map((watch) => (
          <View key={watch.id} style={styles.watchCard}>
            <View style={styles.watchHeader}>
              <View style={styles.watchMain}>
                <Text style={styles.watchName}>{displayOrMissing(watch.name)}</Text>
                <Text style={styles.watchMeta}>
                  {mapCatalogAreaLabel(watch.area)} | {watch.legacy_id}
                </Text>
              </View>
              <View
                style={[
                  styles.statusBadge,
                  watch.status === 'notified' && styles.statusBadgeNotified,
                ]}>
                <Text
                  style={[
                    styles.statusBadgeText,
                    watch.status === 'notified' && styles.statusBadgeTextNotified,
                  ]}>
                  {mapWatchStatusLabel(watch.status)}
                </Text>
              </View>
            </View>

            <Text style={styles.watchMeta}>
              Dodano: {formatDateTimePl(watch.created_at)}
              {watch.notified_at ? ` | Powiadomiono: ${formatDateTimePl(watch.notified_at)}` : ''}
            </Text>

            <View style={styles.actionsStack}>
              <SecondaryButton
                label="Otwórz kartę w katalogu"
                onPress={() =>
                  router.push({
                    pathname: '/catalog/[area]/[id]',
                    params: { area: watch.area, id: watch.legacy_id },
                  } as Href)
                }
              />
              <DestructiveButton
                label="Usuń obserwację"
                variant="outline"
                loading={removingId === watch.id}
                onPress={() => {
                  void handleRemoveWatch(watch);
                }}
              />
            </View>
          </View>
        ))}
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
    gap: Spacing.md,
  },
  limitCard: {
    gap: Spacing.sm,
  },
  limitText: {
    color: Colors.textMuted,
    fontSize: 14,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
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
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  emptyAction: {
    marginTop: Spacing.sm,
  },
  watchCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.sm,
  },
  watchHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  watchMain: {
    flex: 1,
    gap: 2,
  },
  watchName: {
    color: Colors.text,
    fontSize: 17,
    lineHeight: 23,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  watchMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  statusBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 3,
    paddingHorizontal: Spacing.sm,
  },
  statusBadgeNotified: {
    backgroundColor: Colors.successBg,
    borderColor: Colors.successBorder,
  },
  statusBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  statusBadgeTextNotified: {
    color: Colors.success,
  },
  actionsStack: {
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
});
