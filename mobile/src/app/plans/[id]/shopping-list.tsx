import { useFocusEffect, useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import {
  Banner,
  EmptyTabState,
  PrimaryButton,
  SecondaryButton,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import {
  ApiRequestError,
  type PlanShoppingLine,
  type PlanShoppingListData,
  type PlanShoppingMissingItem,
} from '@/lib/api';
import { mapCatalogAreaLabel } from '@/lib/knowledgeBundle';
import { displayOrMissing } from '@/lib/plan';
import { formatPriceGroszePl } from '@/lib/supplies';
import { useSession } from '@/state/session';

function readPlanId(raw?: string | string[]): number | null {
  const single = Array.isArray(raw) ? raw[0] : raw;
  if (!single) {
    return null;
  }
  const parsed = Number.parseInt(single, 10);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
}

export default function PlanShoppingListScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ id?: string | string[] }>();
  const planId = readPlanId(params.id);
  const { api } = useSession();

  const [shopping, setShopping] = useState<PlanShoppingListData | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    variant: 'success' | 'error' | 'info';
    message: string;
  } | null>(null);
  const [addingOfferId, setAddingOfferId] = useState<number | null>(null);
  const [watchingKey, setWatchingKey] = useState<string | null>(null);

  const loadShoppingList = useCallback(
    async (isRefresh = false) => {
      if (!planId) {
        setLoading(false);
        setLoadError('Nieprawidłowy identyfikator planu.');
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const data = await api.getPlanShoppingList(planId);
        setShopping(data);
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
    [api, planId]
  );

  useFocusEffect(
    useCallback(() => {
      void loadShoppingList(false);
    }, [loadShoppingList])
  );

  async function handleAddOfferToCart(line: PlanShoppingLine) {
    setNotice(null);
    setAddingOfferId(line.offer_id);
    try {
      const qty = Math.max(1, line.wanted_qty);
      await api.addCartItem(line.offer_id, qty);
      setNotice({
        variant: 'success',
        message: `Dodano do koszyka: ${displayOrMissing(line.name)} (${qty} szt.).`,
      });
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setAddingOfferId(null);
    }
  }

  async function handleWatchMissing(item: PlanShoppingMissingItem) {
    const key = `${item.area}:${item.catalog_id}`;
    setNotice(null);
    setWatchingKey(key);
    try {
      await api.addWatch(item.area, item.catalog_id);
      setNotice({
        variant: 'success',
        message: `Dodano obserwację dla „${displayOrMissing(item.name)}”.`,
      });
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setWatchingKey(null);
    }
  }

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadShoppingList(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}
        {notice ? <Banner variant={notice.variant} message={notice.message} /> : null}

        {loading && !shopping ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie ofert dla planu…</Text>
          </View>
        ) : null}

        {shopping ? (
          <>
            {shopping.city ? (
              <Text style={styles.cityMeta}>Wybrane miasto konta: {shopping.city}</Text>
            ) : null}

            {shopping.groups.length === 0 && shopping.missing.length === 0 ? (
              <EmptyTabState
                title="Brak pozycji na liście zakupów"
                description="Dodaj gatunki lub rośliny w planie, aby zobaczyć dopasowane oferty sklepów."
              />
            ) : null}

            {shopping.groups.map((group, groupIndex) => (
              <View key={`${group.shop_name}-${groupIndex}`} style={styles.card}>
                <View style={styles.shopHeader}>
                  <Text style={styles.sectionTitle}>{displayOrMissing(group.shop_name)}</Text>
                  <Text style={styles.mutedText}>
                    {[group.location_name, group.location_address, group.location_city]
                      .filter((v) => typeof v === 'string' && v.trim() !== '')
                      .join(', ') || 'brak danych'}
                  </Text>
                </View>

                <View style={styles.linesList}>
                  {group.lines.map((line) => (
                    <View key={`${line.offer_id}-${line.catalog_id}`} style={styles.lineCard}>
                      <View style={styles.lineTop}>
                        <Text style={styles.lineName}>{displayOrMissing(line.name)}</Text>
                        <Text style={styles.linePrice}>
                          {formatPriceGroszePl(line.price_grosze)}
                        </Text>
                      </View>
                      <Text style={styles.lineMeta}>
                        {mapCatalogAreaLabel(line.area)} | Potrzeba: {line.wanted_qty} szt. |
                        Dostępne: {line.free_qty} szt.
                        {line.variant ? ` | ${line.variant}` : ''}
                      </Text>
                      <Text style={styles.deliveryMeta}>
                        {line.in_stock ? 'Na stanie' : 'Do potwierdzenia'}
                        {line.delivery_from_label ? ` | ${line.delivery_from_label}` : ''}
                      </Text>

                      <View style={styles.lineActions}>
                        <PrimaryButton
                          label={`Dodaj do koszyka (${line.wanted_qty} szt.)`}
                          loading={addingOfferId === line.offer_id}
                          onPress={() => {
                            void handleAddOfferToCart(line);
                          }}
                        />
                        <SecondaryButton
                          label="Karta katalogu"
                          onPress={() =>
                            router.push({
                              pathname: '/catalog/[area]/[id]',
                              params: { area: line.area, id: line.catalog_id },
                            } as Href)
                          }
                        />
                      </View>
                    </View>
                  ))}
                </View>
              </View>
            ))}

            {shopping.missing.length > 0 ? (
              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Pozycje bez dostępnych ofert</Text>
                <View style={styles.linesList}>
                  {shopping.missing.map((item) => {
                    const key = `${item.area}:${item.catalog_id}`;
                    return (
                      <View key={key} style={styles.lineCard}>
                        <Text style={styles.lineName}>{displayOrMissing(item.name)}</Text>
                        <Text style={styles.lineMeta}>
                          {mapCatalogAreaLabel(item.area)} | {item.catalog_id} | Potrzeba:{' '}
                          {item.wanted_qty} szt.
                        </Text>
                        <View style={styles.lineActions}>
                          <SecondaryButton
                            label="Daj znać, gdy będzie dostępne"
                            loading={watchingKey === key}
                            onPress={() => {
                              void handleWatchMissing(item);
                            }}
                          />
                          <SecondaryButton
                            label="Karta katalogu"
                            onPress={() =>
                              router.push({
                                pathname: '/catalog/[area]/[id]',
                                params: { area: item.area, id: item.catalog_id },
                              } as Href)
                            }
                          />
                        </View>
                      </View>
                    );
                  })}
                </View>
              </View>
            ) : null}

            <SecondaryButton
              label="Przejdź do koszyka"
              onPress={() => router.push('/cart' as Href)}
            />
          </>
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
  cityMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    fontFamily: FontFamily,
  },
  card: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  shopHeader: {
    gap: 2,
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
  linesList: {
    gap: Spacing.md,
  },
  lineCard: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    backgroundColor: Colors.surfaceSubtle,
    gap: Spacing.xs,
  },
  lineTop: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
  },
  lineName: {
    flex: 1,
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  linePrice: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  lineMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  deliveryMeta: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  lineActions: {
    gap: Spacing.xs,
    marginTop: Spacing.xs,
  },
});
