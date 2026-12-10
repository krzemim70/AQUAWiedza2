import { useFocusEffect, useRouter, type Href } from 'expo-router';
import { useCallback, useRef, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup } from '@/components/aquarium';
import { openOfferUrl } from '@/components/supplies';
import {
  Banner,
  CheckboxField,
  DestructiveButton,
  EmptyTabState,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type CartData,
  type CartLineItem,
  type CartShopGroup,
  type SubmitCartPayload,
  type SubmitCartResponse,
} from '@/lib/api';
import {
  createCartSubmitSession,
  formatGroupDeliveryFromLabel,
  isRetryableCartSubmitError,
} from '@/lib/commerce';
import { displayOrMissing } from '@/lib/plan';
import { formatPriceGroszePl } from '@/lib/supplies';
import { useSession } from '@/state/session';

const PAYMENT_MODE_OPTIONS: readonly { value: 'online' | 'at_pickup'; label: string }[] = [
  { value: 'online', label: 'Online' },
  { value: 'at_pickup', label: 'Przy odbiorze' },
] as const;

export default function CartScreen() {
  const router = useRouter();
  const { api, isAuthenticated } = useSession();

  const submitSessionRef = useRef(createCartSubmitSession());

  const [cart, setCart] = useState<CartData | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<{
    variant: 'success' | 'error' | 'info' | 'warning';
    message: string;
  } | null>(null);

  const [busyOfferId, setBusyOfferId] = useState<number | null>(null);
  const [openSellerShopId, setOpenSellerShopId] = useState<number | null>(null);
  const [paymentModes, setPaymentModes] = useState<Record<string, 'online' | 'at_pickup'>>({});

  const [phoneInput, setPhoneInput] = useState('');
  const [phoneError, setPhoneError] = useState<string | null>(null);
  const [livingNoticeChecked, setLivingNoticeChecked] = useState(false);
  const [livingNoticeError, setLivingNoticeError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [hasPendingSubmitKey, setHasPendingSubmitKey] = useState(false);
  const [submitResult, setSubmitResult] = useState<SubmitCartResponse | null>(null);

  const syncDefaultPaymentModes = useCallback((nextCart: CartData) => {
    setPaymentModes((prev) => {
      const next: Record<string, 'online' | 'at_pickup'> = {};
      for (const group of nextCart.groups) {
        const key = String(group.shop_id);
        const existing = prev[key];
        if (
          existing &&
          ((existing === 'online' && group.can_online) ||
            (existing === 'at_pickup' && group.can_at_pickup))
        ) {
          next[key] = existing;
        } else {
          next[key] =
            group.default_payment_mode === 'online' ? 'online' : 'at_pickup';
        }
      }
      return next;
    });
  }, []);

  const loadCart = useCallback(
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
        const fetched = await api.getCart();
        setCart(fetched);
        syncDefaultPaymentModes(fetched);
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
    [api, isAuthenticated, syncDefaultPaymentModes]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadCart(false);
      }
    }, [isAuthenticated, loadCart])
  );

  async function handleUpdateQty(line: CartLineItem, nextQty: number) {
    setActionNotice(null);
    setBusyOfferId(line.offer_id);
    try {
      const updated =
        nextQty <= 0
          ? await api.removeCartItem(line.offer_id)
          : await api.updateCartItem(line.offer_id, nextQty);
      submitSessionRef.current.reset();
      setHasPendingSubmitKey(false);
      setCart(updated);
      syncDefaultPaymentModes(updated);
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setActionNotice({ variant: 'error', message });
    } finally {
      setBusyOfferId(null);
    }
  }

  async function handleAddUpsell(offerId: number, name: string) {
    setActionNotice(null);
    setBusyOfferId(offerId);
    try {
      const updated = await api.addCartItem(offerId, 1);
      submitSessionRef.current.reset();
      setHasPendingSubmitKey(false);
      setCart(updated);
      syncDefaultPaymentModes(updated);
      setActionNotice({
        variant: 'success',
        message: `Dodano do koszyka: ${displayOrMissing(name)}.`,
      });
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setActionNotice({ variant: 'error', message });
    } finally {
      setBusyOfferId(null);
    }
  }

  async function handleSubmitCart() {
    if (!cart || cart.groups.length === 0) {
      return;
    }

    if (cart.price_changed) {
      router.push('/cart/accept-prices' as Href);
      return;
    }

    setPhoneError(null);
    setLivingNoticeError(null);
    setActionNotice(null);

    const trimmedPhone = phoneInput.trim();
    let hasError = false;
    if (trimmedPhone === '') {
      setPhoneError('Podaj numer telefonu do kontaktu ze sklepem.');
      hasError = true;
    }
    if (cart.needs_living_notice && !livingNoticeChecked) {
      setLivingNoticeError(
        'Potwierdź zapoznanie się z informacją o braku prawa odstąpienia dla żywych zwierząt.'
      );
      hasError = true;
    }
    if (hasError) {
      return;
    }

    const payload: SubmitCartPayload = {
      phone: trimmedPhone,
      living_notice: cart.needs_living_notice ? livingNoticeChecked : false,
      payment_modes: paymentModes,
    };

    setSubmitting(true);
    try {
      const { response } = await submitSessionRef.current.submit(
        cart,
        payload,
        (body, key) => api.submitCart(body, key)
      );
      setSubmitResult(response);
      setActionNotice({
        variant: 'success',
        message: response.idempotent_replay
          ? 'Zamówienie zostało już wcześniej przyjęte (ponowne potwierdzenie bez duplikatu).'
          : `Wysłano zamówienie (${response.orders.length}).`,
      });
      await loadCart(true);
    } catch (error) {
      if (isRetryableCartSubmitError(error)) {
        setActionNotice({
          variant: 'warning',
          message:
            'Brak połączenia lub błąd serwera podczas wysyłki. Dotknij „Wyślij zamówienie” ponownie, aby ponowić próbę tym samym kluczem bez tworzenia duplikatu.',
        });
      } else if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          if (error.fieldErrors.phone?.[0]) {
            setPhoneError(error.fieldErrors.phone[0]);
          }
          if (error.fieldErrors.living_notice?.[0]) {
            setLivingNoticeError(error.fieldErrors.living_notice[0]);
          }
          const cartIssue = error.fieldErrors.cart?.[0] ?? error.fieldErrors.payment_modes?.[0];
          if (cartIssue) {
            setActionNotice({ variant: 'error', message: cartIssue });
          } else if (!error.fieldErrors.phone && !error.fieldErrors.living_notice) {
            setActionNotice({ variant: 'error', message: error.message });
          }
          void loadCart(true);
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setActionNotice({ variant: 'error', message: error.message });
        }
      } else {
        setActionNotice({ variant: 'error', message: 'Brak połączenia' });
      }
    } finally {
      setHasPendingSubmitKey(submitSessionRef.current.getPendingKey() !== null);
      setSubmitting(false);
    }
  }

  function renderSellerBox(group: CartShopGroup) {
    const isOpen = openSellerShopId === group.shop_id;
    const seller = group.seller;

    return (
      <View style={styles.sellerWrapper}>
        <Pressable
          accessibilityRole="button"
          accessibilityState={{ expanded: isOpen }}
          onPress={() =>
            setOpenSellerShopId((prev) => (prev === group.shop_id ? null : group.shop_id))
          }
          style={({ pressed }) => [styles.sellerToggle, pressed && styles.pressed]}>
          <Text style={styles.sellerToggleText}>
            {isOpen ? 'Ukryj dane sklepu' : 'Dane sklepu i sprzedawcy'}
          </Text>
        </Pressable>

        {isOpen ? (
          <View style={styles.sellerDetails}>
            <Text style={styles.sellerLine}>
              Sprzedawca: {displayOrMissing(seller?.name ?? group.shop_name)}
            </Text>
            <Text style={styles.sellerLine}>NIP: {displayOrMissing(seller?.nip)}</Text>
            <Text style={styles.sellerLine}>
              Adres: {displayOrMissing(seller?.address ?? group.location_address)}
            </Text>
            <Text style={styles.sellerLine}>
              Kontakt: {displayOrMissing(seller?.contact_phone)} |{' '}
              {displayOrMissing(seller?.contact_email)}
            </Text>
            {seller?.return_policy ? (
              <Text style={styles.sellerLine}>Zwroty: {seller.return_policy}</Text>
            ) : null}
          </View>
        ) : null}
      </View>
    );
  }

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      keyboardShouldPersistTaps="handled"
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadCart(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}
        {actionNotice ? (
          <Banner variant={actionNotice.variant} message={actionNotice.message} />
        ) : null}

        {submitResult && submitResult.orders.length > 0 ? (
          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Potwierdzenie zamówienia</Text>
            {submitResult.orders.map((ord) => (
              <View key={ord.id} style={styles.orderConfirmRow}>
                <Text style={styles.orderConfirmTitle}>
                  {displayOrMissing(ord.shop_name)} ({displayOrMissing(ord.public_id)})
                </Text>
                <Text style={styles.mutedText}>
                  Status: {displayOrMissing(ord.state_label)} | Kwota:{' '}
                  {formatPriceGroszePl(ord.total_grosze)}
                </Text>
                <SecondaryButton
                  label="Otwórz szczegóły zamówienia"
                  onPress={() =>
                    router.push({
                      pathname: '/orders/[id]',
                      params: { id: String(ord.id) },
                    } as Href)
                  }
                />
              </View>
            ))}

            {submitResult.payment?.redirect_url ? (
              <PrimaryButton
                label={`Opłać online (${formatPriceGroszePl(submitResult.payment.amount_grosze)})`}
                onPress={() => {
                  if (submitResult.payment?.redirect_url) {
                    void openOfferUrl(submitResult.payment.redirect_url);
                  }
                }}
              />
            ) : null}
          </View>
        ) : null}

        {loading && !cart ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie koszyka…</Text>
          </View>
        ) : null}

        {cart && cart.groups.length === 0 ? (
          <EmptyTabState
            title="Koszyk jest pusty"
            description="Koszyk jest pusty. Przejdź do ofert z listy zakupów planu lub uzupełnij zapasy.">
            <View style={styles.stackActions}>
              <PrimaryButton
                label="Plany akwarium"
                onPress={() => router.push('/plans' as Href)}
              />
              <SecondaryButton
                label="Moje zamówienia"
                onPress={() => router.push('/orders' as Href)}
              />
            </View>
          </EmptyTabState>
        ) : null}

        {cart && cart.groups.length > 0 ? (
          <>
            {cart.price_changed ? (
              <View style={styles.card}>
                <Banner
                  variant="warning"
                  message={
                    cart.price_change_message ??
                    'Ceny części pozycji w koszyku uległy zmianie. Zaakceptuj nowe ceny przed wysyłką.'
                  }
                />
                <PrimaryButton
                  label="Sprawdź i zaakceptuj nowe ceny"
                  onPress={() => router.push('/cart/accept-prices' as Href)}
                />
              </View>
            ) : null}

            {cart.groups.map((group) => {
              const threshold = group.free_delivery_threshold;
              const deliveryFromText = formatGroupDeliveryFromLabel(group);
              const modeLabel = group.mixed
                ? 'Mieszany (rozdziel zamówienia)'
                : group.in_stock
                  ? 'Na stanie'
                  : 'Do potwierdzenia';

              return (
                <View key={group.shop_id} style={styles.card}>
                  <View style={styles.shopHeader}>
                    <View style={styles.shopHeaderMain}>
                      <Text style={styles.sectionTitle}>{displayOrMissing(group.shop_name)}</Text>
                      <Text style={styles.mutedText}>
                        {[group.location_name, group.location_address, group.location_city]
                          .filter((v) => typeof v === 'string' && v.trim() !== '')
                          .join(', ') || 'brak danych'}
                      </Text>
                    </View>
                    <View style={styles.modeBadge}>
                      <Text style={styles.modeBadgeText}>{modeLabel}</Text>
                    </View>
                  </View>

                  <View style={styles.deliveryInfoRow}>
                    <Text style={styles.deliveryFromText}>{deliveryFromText}</Text>
                    <Text style={styles.subtotalText}>
                      Suma: {formatPriceGroszePl(group.items_subtotal_grosze)}
                    </Text>
                  </View>

                  {threshold && threshold.free_from_grosze !== null ? (
                    <View style={styles.thresholdBox}>
                      <Text style={styles.thresholdText}>
                        {threshold.free_reached
                          ? 'Osiągnięto próg darmowej dostawy.'
                          : `Do darmowej dostawy (od ${formatPriceGroszePl(
                              threshold.free_from_grosze
                            )}) brakuje: ${formatPriceGroszePl(threshold.missing_grosze)}.`}
                      </Text>
                      {typeof threshold.progress_percent === 'number' ? (
                        <View style={styles.progressTrack}>
                          <View
                            style={[
                              styles.progressFill,
                              {
                                width: `${Math.max(0, Math.min(100, threshold.progress_percent))}%`,
                              },
                            ]}
                          />
                        </View>
                      ) : null}
                    </View>
                  ) : null}

                  {renderSellerBox(group)}

                  <View style={styles.itemsList}>
                    {group.items.map((line) => {
                      const isBusy = busyOfferId === line.offer_id;
                      return (
                        <View key={line.offer_id} style={styles.lineCard}>
                          <View style={styles.lineTop}>
                            <View style={styles.lineTitleBox}>
                              <Text style={styles.lineName}>{displayOrMissing(line.name)}</Text>
                              {line.variant ? (
                                <Text style={styles.lineVariant}>{line.variant}</Text>
                              ) : null}
                            </View>
                            <Text style={styles.lineTotal}>
                              {formatPriceGroszePl(line.line_total_grosze)}
                            </Text>
                          </View>

                          <Text style={styles.lineUnitPrice}>
                            Cena szt.: {formatPriceGroszePl(line.price_grosze)}
                            {line.price_changed
                              ? ` (wcześniej: ${formatPriceGroszePl(line.price_seen_grosze)})`
                              : ''}
                          </Text>

                          {line.issue ? <Banner variant="warning" message={line.issue} /> : null}

                          <View style={styles.lineControls}>
                            <View style={styles.stepper}>
                              <Pressable
                                accessibilityRole="button"
                                accessibilityLabel={`Zmniejsz ilość ${displayOrMissing(line.name)}`}
                                disabled={isBusy}
                                onPress={() => {
                                  void handleUpdateQty(line, line.qty - 1);
                                }}
                                style={({ pressed }) => [
                                  styles.stepButton,
                                  pressed && styles.pressed,
                                ]}>
                                <Text style={styles.stepButtonText}>-</Text>
                              </Pressable>
                              <Text style={styles.stepQty}>{line.qty}</Text>
                              <Pressable
                                accessibilityRole="button"
                                accessibilityLabel={`Zwiększ ilość ${displayOrMissing(line.name)}`}
                                disabled={isBusy}
                                onPress={() => {
                                  void handleUpdateQty(line, line.qty + 1);
                                }}
                                style={({ pressed }) => [
                                  styles.stepButton,
                                  pressed && styles.pressed,
                                ]}>
                                <Text style={styles.stepButtonText}>+</Text>
                              </Pressable>
                            </View>

                            <DestructiveButton
                              label="Usuń"
                              variant="outline"
                              loading={isBusy}
                              onPress={() => {
                                void handleUpdateQty(line, 0);
                              }}
                            />
                          </View>
                        </View>
                      );
                    })}
                  </View>

                  {group.can_online && group.can_at_pickup ? (
                    <View style={styles.fieldBlock}>
                      <Text style={styles.fieldLabel}>Sposób płatności w tym sklepie</Text>
                      <ChoiceChipGroup
                        options={PAYMENT_MODE_OPTIONS}
                        selected={paymentModes[String(group.shop_id)] ?? 'at_pickup'}
                        onSelect={(mode) => {
                          submitSessionRef.current.reset();
                          setHasPendingSubmitKey(false);
                          setPaymentModes((prev) => ({
                            ...prev,
                            [String(group.shop_id)]: mode,
                          }));
                        }}
                      />
                    </View>
                  ) : null}

                  {group.upsell.enabled && group.upsell.suggestions.length > 0 ? (
                    <View style={styles.upsellBlock}>
                      <Text style={styles.fieldLabel}>Propozycje uzupełnienia ze sklepu</Text>
                      {group.upsell.suggestions.slice(0, 3).map((sug) => (
                        <View key={sug.offer_id} style={styles.upsellRow}>
                          <View style={styles.lineTitleBox}>
                            <Text style={styles.upsellName}>{displayOrMissing(sug.name)}</Text>
                            <Text style={styles.lineUnitPrice}>
                              {formatPriceGroszePl(sug.price_grosze)}
                              {sug.delivery_from_label ? ` | ${sug.delivery_from_label}` : ''}
                            </Text>
                          </View>
                          <Pressable
                            accessibilityRole="button"
                            disabled={busyOfferId === sug.offer_id}
                            onPress={() => {
                              void handleAddUpsell(sug.offer_id, sug.name);
                            }}
                            style={({ pressed }) => [
                              styles.upsellAddButton,
                              pressed && styles.pressed,
                            ]}>
                            <Text style={styles.upsellAddText}>Dodaj</Text>
                          </Pressable>
                        </View>
                      ))}
                    </View>
                  ) : null}
                </View>
              );
            })}

            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Podsumowanie i wysyłka</Text>

              <View style={styles.summaryRow}>
                <Text style={styles.mutedText}>Pozycji w koszyku: {cart.items_count}</Text>
                <Text style={styles.grandTotal}>{formatPriceGroszePl(cart.total_grosze)}</Text>
              </View>

              {cart.blocked ? (
                <Banner
                  variant="error"
                  message="Część pozycji w koszyku ma blokujący problem (np. brak dostępnej ilości lub mieszane tryby w jednym sklepie). Popraw koszyk przed wysłaniem."
                />
              ) : null}

              <TextField
                label="Numer telefonu do kontaktu"
                value={phoneInput}
                onChangeText={(value) => {
                  setPhoneInput(value);
                  if (phoneError) {
                    setPhoneError(null);
                  }
                }}
                placeholder="np. +48 500 600 700"
                keyboardType="phone-pad"
                error={phoneError}
              />

              {cart.needs_living_notice ? (
                <CheckboxField
                  checked={livingNoticeChecked}
                  onToggle={() => {
                    setLivingNoticeChecked((prev) => !prev);
                    if (livingNoticeError) {
                      setLivingNoticeError(null);
                    }
                  }}
                  label={
                    cart.withdrawal_notice.text.trim() !== ''
                      ? cart.withdrawal_notice.text
                      : 'Potwierdzam zapoznanie się z informacją o braku prawa odstąpienia dla żywych zwierząt.'
                  }
                  error={livingNoticeError}
                />
              ) : null}

              {cart.price_changed ? (
                <PrimaryButton
                  label="Zaakceptuj nowe ceny przed wysyłką"
                  onPress={() => router.push('/cart/accept-prices' as Href)}
                />
              ) : (
                <PrimaryButton
                  label={
                    hasPendingSubmitKey
                      ? 'Ponów wysyłkę zamówienia'
                      : 'Wyślij zamówienie'
                  }
                  loading={submitting}
                  onPress={() => {
                    void handleSubmitCart();
                  }}
                />
              )}
            </View>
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
  stackActions: {
    gap: Spacing.sm,
    marginTop: Spacing.sm,
  },
  orderConfirmRow: {
    borderWidth: 1,
    borderColor: Colors.successBorder,
    backgroundColor: Colors.successBg,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  orderConfirmTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  shopHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  shopHeaderMain: {
    flex: 1,
    gap: 2,
  },
  modeBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 3,
    paddingHorizontal: Spacing.sm,
  },
  modeBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  deliveryInfoRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  deliveryFromText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  subtotalText: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  thresholdBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  thresholdText: {
    color: Colors.text,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  progressTrack: {
    height: 8,
    backgroundColor: Colors.border,
    borderRadius: 4,
    overflow: 'hidden',
  },
  progressFill: {
    height: '100%',
    backgroundColor: Colors.accent,
  },
  sellerWrapper: {
    gap: Spacing.xs,
  },
  sellerToggle: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    alignSelf: 'flex-start',
  },
  sellerToggleText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    textDecorationLine: 'underline',
    fontFamily: FontFamily,
  },
  sellerDetails: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: 4,
  },
  sellerLine: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  itemsList: {
    gap: Spacing.md,
  },
  lineCard: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
    backgroundColor: Colors.surfaceSubtle,
  },
  lineTop: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  lineTitleBox: {
    flex: 1,
    gap: 2,
  },
  lineName: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  lineVariant: {
    color: Colors.textMuted,
    fontSize: 13,
    fontFamily: FontFamily,
  },
  lineTotal: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  lineUnitPrice: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  lineControls: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
    flexWrap: 'wrap',
  },
  stepper: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.xs,
  },
  stepButton: {
    minWidth: TouchTarget.min,
    minHeight: TouchTarget.min,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
    alignItems: 'center',
    justifyContent: 'center',
  },
  stepButtonText: {
    color: Colors.text,
    fontSize: 18,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  stepQty: {
    minWidth: 28,
    textAlign: 'center',
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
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
  upsellBlock: {
    gap: Spacing.xs,
    paddingTop: Spacing.sm,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  upsellRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.sm,
    backgroundColor: Colors.surface,
  },
  upsellName: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  upsellAddButton: {
    minWidth: TouchTarget.min,
    minHeight: TouchTarget.min,
    paddingHorizontal: Spacing.md,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.accent,
    backgroundColor: Colors.accentSoftBg,
    alignItems: 'center',
    justifyContent: 'center',
  },
  upsellAddText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  summaryRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
  },
  grandTotal: {
    color: Colors.text,
    fontSize: 22,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
