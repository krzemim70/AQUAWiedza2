import { useFocusEffect, useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { Banner, PrimaryButton, SecondaryButton } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import { ApiRequestError, type CartData } from '@/lib/api';
import { extractChangedPriceLines } from '@/lib/commerce';
import { displayOrMissing } from '@/lib/plan';
import { formatPriceGroszePl } from '@/lib/supplies';
import { useSession } from '@/state/session';

export default function CartAcceptPricesScreen() {
  const router = useRouter();
  const { api } = useSession();

  const [cart, setCart] = useState<CartData | null>(null);
  const [loading, setLoading] = useState(true);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [accepting, setAccepting] = useState(false);

  const loadCart = useCallback(async () => {
    setLoading(true);
    setErrorMessage(null);
    try {
      const data = await api.getCart();
      setCart(data);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          setErrorMessage(error.message);
        }
      } else {
        setErrorMessage('Brak połączenia');
      }
    } finally {
      setLoading(false);
    }
  }, [api]);

  useFocusEffect(
    useCallback(() => {
      void loadCart();
    }, [loadCart])
  );

  async function handleAcceptPrices() {
    setErrorMessage(null);
    setAccepting(true);
    try {
      await api.acceptCartPrices();
      router.back();
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          setErrorMessage(error.message);
        }
      } else {
        setErrorMessage('Brak połączenia');
      }
    } finally {
      setAccepting(false);
    }
  }

  const changedLines = extractChangedPriceLines(cart);

  return (
    <ScrollView contentContainerStyle={styles.content}>
      <View style={styles.container}>
        {errorMessage ? <Banner variant="error" message={errorMessage} /> : null}

        {loading && !cart ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Sprawdzanie cen w koszyku…</Text>
          </View>
        ) : null}

        {cart ? (
          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Akceptacja zmiany cen</Text>

            {changedLines.length === 0 ? (
              <>
                <Banner
                  variant="success"
                  message="Wszystkie ceny w koszyku są aktualne. Możesz wrócić i wysłać zamówienie."
                />
                <PrimaryButton label="Wróć do koszyka" onPress={() => router.back()} />
              </>
            ) : (
              <>
                <Banner
                  variant="warning"
                  message={
                    cart.price_change_message ??
                    'Ceny części pozycji w koszyku uległy zmianie. Zaakceptuj nowe ceny przed wysyłką zamówienia.'
                  }
                />

                <View style={styles.linesList}>
                  {changedLines.map((line) => (
                    <View key={line.offer_id} style={styles.lineCard}>
                      <Text style={styles.lineName}>{displayOrMissing(line.name)}</Text>
                      <Text style={styles.mutedText}>
                        {displayOrMissing(line.shop_name)}
                        {line.variant ? ` | ${line.variant}` : ''} | Ilość: {line.qty} szt.
                      </Text>

                      <View style={styles.priceCompareRow}>
                        <View style={styles.priceTile}>
                          <Text style={styles.priceLabel}>Poprzednia cena</Text>
                          <Text style={styles.oldPrice}>
                            {formatPriceGroszePl(line.price_seen_grosze)}
                          </Text>
                        </View>
                        <View style={styles.priceTile}>
                          <Text style={styles.priceLabel}>Nowa cena</Text>
                          <Text style={styles.newPrice}>
                            {formatPriceGroszePl(line.price_grosze)}
                          </Text>
                        </View>
                      </View>
                    </View>
                  ))}
                </View>

                <View style={styles.summaryRow}>
                  <Text style={styles.mutedText}>Nowa suma koszyka</Text>
                  <Text style={styles.newTotal}>{formatPriceGroszePl(cart.total_grosze)}</Text>
                </View>

                <View style={styles.stackActions}>
                  <PrimaryButton
                    label="Akceptuję nowe ceny"
                    loading={accepting}
                    onPress={() => {
                      void handleAcceptPrices();
                    }}
                  />
                  <SecondaryButton label="Wróć do koszyka" onPress={() => router.back()} />
                </View>
              </>
            )}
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
    gap: Spacing.sm,
  },
  lineCard: {
    borderWidth: 1,
    borderColor: Colors.warningBorder,
    backgroundColor: Colors.warningBg,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  lineName: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  priceCompareRow: {
    flexDirection: 'row',
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  priceTile: {
    flex: 1,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.sm,
    gap: 2,
  },
  priceLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  oldPrice: {
    color: Colors.textMuted,
    fontSize: 15,
    textDecorationLine: 'line-through',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  newPrice: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  summaryRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    paddingTop: Spacing.xs,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  newTotal: {
    color: Colors.text,
    fontSize: 20,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  stackActions: {
    gap: Spacing.sm,
  },
});
