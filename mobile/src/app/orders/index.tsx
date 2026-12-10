import { useFocusEffect, useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { Banner, EmptyTabState, PrimaryButton } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import { ApiRequestError, type OrderSummary } from '@/lib/api';
import { mapOrderSummaryView, type OrderTone } from '@/lib/commerce';
import { useSession } from '@/state/session';

function toneColors(tone: OrderTone) {
  if (tone === 'danger') {
    return { bg: Colors.dangerBg, border: Colors.dangerBorder, text: Colors.danger };
  }
  if (tone === 'warning') {
    return { bg: Colors.warningBg, border: Colors.warningBorder, text: Colors.warning };
  }
  if (tone === 'success') {
    return { bg: Colors.successBg, border: Colors.successBorder, text: Colors.success };
  }
  return { bg: Colors.infoBg, border: Colors.infoBorder, text: Colors.info };
}

export default function OrdersListScreen() {
  const router = useRouter();
  const { api, isAuthenticated } = useSession();

  const [orders, setOrders] = useState<OrderSummary[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);

  const loadOrders = useCallback(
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
        const list = await api.getOrders();
        setOrders(list);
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
        void loadOrders(false);
      }
    }, [isAuthenticated, loadOrders])
  );

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadOrders(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}

        {loading && orders.length === 0 ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie zamówień…</Text>
          </View>
        ) : null}

        {!loading && orders.length === 0 ? (
          <EmptyTabState
            title="Brak zamówień"
            description="Nie masz jeszcze złożonych zamówień w sklepach Aikwarium.">
            <View style={styles.emptyAction}>
              <PrimaryButton label="Otwórz koszyk" onPress={() => router.push('/cart' as Href)} />
            </View>
          </EmptyTabState>
        ) : null}

        {orders.map((order) => {
          const view = mapOrderSummaryView(order);
          const palette = toneColors(view.stateTone);

          return (
            <Pressable
              key={order.id}
              accessibilityRole="button"
              accessibilityLabel={`Zamówienie ${view.publicId} w sklepie ${view.shopName}`}
              onPress={() =>
                router.push({
                  pathname: '/orders/[id]',
                  params: { id: String(order.id) },
                } as Href)
              }
              style={({ pressed }) => [styles.orderCard, pressed && styles.orderCardPressed]}>
              <View style={styles.orderHeader}>
                <Text style={styles.shopName}>{view.shopName}</Text>
                <Text style={styles.totalText}>{view.totalLabel}</Text>
              </View>

              <Text style={styles.metaText}>
                Nr {view.publicId} | {view.createdAtLabel}
              </Text>
              <Text style={styles.metaText}>
                {view.locationLabel} | {view.fulfilmentMethodLabel}
              </Text>

              <View style={styles.badgesRow}>
                <View
                  style={[
                    styles.statusBadge,
                    { backgroundColor: palette.bg, borderColor: palette.border },
                  ]}>
                  <Text style={[styles.statusBadgeText, { color: palette.text }]}>
                    {view.stateLabel}
                  </Text>
                </View>

                {view.pickupCodeDisplay ? (
                  <View style={styles.pickupPill}>
                    <Text style={styles.pickupPillText}>
                      Kod odbioru: {view.pickupCodeDisplay}
                    </Text>
                  </View>
                ) : null}
              </View>
            </Pressable>
          );
        })}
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
  orderCard: {
    minHeight: TouchTarget.min,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.xs,
  },
  orderCardPressed: {
    backgroundColor: Colors.surfaceSubtle,
  },
  orderHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
  },
  shopName: {
    flex: 1,
    color: Colors.text,
    fontSize: 17,
    lineHeight: 23,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  totalText: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  metaText: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  badgesRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.xs,
    marginTop: Spacing.xs,
  },
  statusBadge: {
    borderWidth: 1,
    borderRadius: Radius.control,
    paddingVertical: 3,
    paddingHorizontal: Spacing.sm,
  },
  statusBadgeText: {
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  pickupPill: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 3,
    paddingHorizontal: Spacing.sm,
  },
  pickupPillText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
});
