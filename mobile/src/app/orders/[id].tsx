import { Stack, useFocusEffect, useLocalSearchParams, useRouter, type Href } from 'expo-router';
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

import { Ean13Barcode } from '@/components/Ean13Barcode';
import {
  Banner,
  DestructiveButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import { ApiRequestError, type OrderDetail } from '@/lib/api';
import { mapOrderDetailView, type OrderTone } from '@/lib/commerce';
import { formatDateTimePl } from '@/lib/plan';
import { useSession } from '@/state/session';

const RATING_OPTIONS: readonly number[] = [1, 2, 3, 4, 5] as const;

function readOrderId(raw?: string | string[]): number | null {
  const single = Array.isArray(raw) ? raw[0] : raw;
  if (!single) {
    return null;
  }
  const parsed = Number.parseInt(single, 10);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
}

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

export default function OrderDetailScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ id?: string | string[] }>();
  const orderId = readOrderId(params.id);
  const { api } = useSession();

  const [order, setOrder] = useState<OrderDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    variant: 'success' | 'error' | 'info' | 'warning';
    message: string;
  } | null>(null);

  const [cancelOpen, setCancelOpen] = useState(false);
  const [cancelReason, setCancelReason] = useState('');
  const [cancelling, setCancelling] = useState(false);

  const [acceptingAdjustment, setAcceptingAdjustment] = useState(false);
  const [reordering, setReordering] = useState(false);

  const [rating, setRating] = useState<number>(5);
  const [reviewComment, setReviewComment] = useState('');
  const [submittingReview, setSubmittingReview] = useState(false);

  const loadOrder = useCallback(
    async (isRefresh = false) => {
      if (!orderId) {
        setLoading(false);
        setLoadError('Nieprawidłowy identyfikator zamówienia.');
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const fetched = await api.getOrder(orderId);
        setOrder(fetched);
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
    [api, orderId]
  );

  useFocusEffect(
    useCallback(() => {
      void loadOrder(false);
    }, [loadOrder])
  );

  async function handleCloseOrder() {
    if (!order) {
      return;
    }
    setNotice(null);
    setCancelling(true);
    try {
      const updated = await api.closeOrder(order.id, cancelReason);
      setOrder(updated);
      setCancelOpen(false);
      setCancelReason('');
      setNotice({ variant: 'success', message: 'Zamówienie zostało anulowane.' });
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setCancelling(false);
    }
  }

  async function handleAcceptAdjustment() {
    if (!order) {
      return;
    }
    setNotice(null);
    setAcceptingAdjustment(true);
    try {
      const updated = await api.acceptOrderAdjustment(order.id);
      setOrder(updated);
      setNotice({ variant: 'success', message: 'Zaakceptowano skorygowaną ilość.' });
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setAcceptingAdjustment(false);
    }
  }

  async function handleReorder() {
    if (!order) {
      return;
    }
    setNotice(null);
    setReordering(true);
    try {
      const result = await api.reorderOrder(order.id);
      const issuesText =
        result.issues.length > 0 ? ` Uwagi: ${result.issues.join(' ')}` : '';
      setNotice({
        variant: result.added_count > 0 ? 'success' : 'warning',
        message: `Dodano pozycji do koszyka: ${result.added_count}.${issuesText}`,
      });
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setReordering(false);
    }
  }

  async function handleSubmitReview() {
    if (!order) {
      return;
    }
    setNotice(null);
    setSubmittingReview(true);
    try {
      await api.reviewOrder(order.id, {
        rating,
        comment: reviewComment.trim() !== '' ? reviewComment.trim() : null,
      });
      setReviewComment('');
      setNotice({ variant: 'success', message: 'Dziękujemy! Twoja ocena sklepu została zapisana.' });
      await loadOrder(true);
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setNotice({ variant: 'error', message });
    } finally {
      setSubmittingReview(false);
    }
  }

  const view = order ? mapOrderDetailView(order) : null;
  const statusPalette = view ? toneColors(view.stateTone) : null;

  return (
    <>
      <Stack.Screen options={{ title: view ? `Zamówienie ${view.publicId}` : 'Szczegóły zamówienia' }} />
      <ScrollView
        contentContainerStyle={styles.content}
        keyboardShouldPersistTaps="handled"
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              void loadOrder(true);
            }}
            tintColor={Colors.accent}
          />
        }>
        <View style={styles.container}>
          {loadError ? <Banner variant="error" message={loadError} /> : null}
          {notice ? <Banner variant={notice.variant} message={notice.message} /> : null}

          {loading && !view ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wczytywanie zamówienia…</Text>
            </View>
          ) : null}

          {view && statusPalette ? (
            <>
              {(view.pickupCodeDisplay || view.ean13) ? (
                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Odbiór zamówienia</Text>

                  {view.pickupCodeDisplay ? (
                    <View style={styles.pickupCodeBox}>
                      <Text style={styles.pickupCodeLabel}>Kod odbioru</Text>
                      <Text style={styles.pickupCodeValue} selectable>
                        {view.pickupCodeDisplay}
                      </Text>
                      <Text style={styles.pickupCodeHint}>
                        Podaj ten 6-cyfrowy kod sprzedawcy podczas odbioru zamówienia.
                      </Text>
                    </View>
                  ) : null}

                  {view.ean13 ? <Ean13Barcode code={view.ean13} /> : null}

                  {view.pickupDueAtLabel ? (
                    <Text style={styles.metaText}>
                      Termin odbioru: {view.pickupDueAtLabel}
                    </Text>
                  ) : null}
                </View>
              ) : null}

              <View style={styles.card}>
                <View style={styles.headerRow}>
                  <View style={styles.headerMain}>
                    <Text style={styles.orderTitle}>{view.shopName}</Text>
                    <Text style={styles.metaText}>
                      Nr {view.publicId} | {view.createdAtLabel}
                    </Text>
                  </View>
                  <View
                    style={[
                      styles.statusBadge,
                      {
                        backgroundColor: statusPalette.bg,
                        borderColor: statusPalette.border,
                      },
                    ]}>
                    <Text style={[styles.statusBadgeText, { color: statusPalette.text }]}>
                      {view.stateLabel}
                    </Text>
                  </View>
                </View>

                {view.rejectionLabel ? (
                  <Banner variant="error" message={`Powód odrzucenia: ${view.rejectionLabel}`} />
                ) : null}

                {view.adjustmentReason ? (
                  <Banner variant="warning" message={`Korekta ilości: ${view.adjustmentReason}`} />
                ) : null}

                <View style={styles.metaList}>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Łącznie</Text>
                    <Text style={styles.metaValueBold}>{view.totalLabel}</Text>
                  </View>
                  {view.deliveryFeeGrosze > 0 ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Dowóz lokalny</Text>
                      <Text style={styles.metaValue}>{view.deliveryFeeLabel}</Text>
                    </View>
                  ) : null}
                  {view.shippingFeeGrosze > 0 ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Wysyłka</Text>
                      <Text style={styles.metaValue}>{view.shippingFeeLabel}</Text>
                    </View>
                  ) : null}
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Opłacono</Text>
                    <Text style={styles.metaValue}>{view.paidLabel}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Płatność</Text>
                    <Text style={styles.metaValue}>{view.paymentModeLabel}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Realizacja</Text>
                    <Text style={styles.metaValue}>
                      {view.fulfilmentMethodLabel} ({view.fulfilmentModeLabel})
                    </Text>
                  </View>
                  {view.trackingNumber ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Przesyłka</Text>
                      <Text style={styles.metaValue}>
                        {[view.shippingCarrier, view.trackingNumber].filter(Boolean).join(': ')}
                      </Text>
                    </View>
                  ) : null}
                </View>

                {view.canAcceptAdjustment ? (
                  <PrimaryButton
                    label="Akceptuję korektę ilości"
                    loading={acceptingAdjustment}
                    onPress={() => {
                      void handleAcceptAdjustment();
                    }}
                  />
                ) : null}

                {view.canReorder ? (
                  <View style={styles.actionsStack}>
                    <SecondaryButton
                      label="Zamów ponownie (dodaj do koszyka)"
                      loading={reordering}
                      onPress={() => {
                        void handleReorder();
                      }}
                    />
                    <SecondaryButton
                      label="Przejdź do koszyka"
                      onPress={() => router.push('/cart' as Href)}
                    />
                  </View>
                ) : null}

                {view.canClose ? (
                  cancelOpen ? (
                    <View style={styles.cancelBox}>
                      <TextField
                        label="Powód anulowania (opcjonalnie)"
                        value={cancelReason}
                        onChangeText={setCancelReason}
                        placeholder="np. Zmiana planów"
                      />
                      <View style={styles.actionsStack}>
                        <DestructiveButton
                          label="Potwierdź anulowanie zamówienia"
                          loading={cancelling}
                          onPress={() => {
                            void handleCloseOrder();
                          }}
                        />
                        <SecondaryButton
                          label="Nie anuluj"
                          onPress={() => {
                            setCancelOpen(false);
                            setCancelReason('');
                          }}
                        />
                      </View>
                    </View>
                  ) : (
                    <DestructiveButton
                      label="Anuluj zamówienie"
                      variant="outline"
                      onPress={() => setCancelOpen(true)}
                    />
                  )
                ) : null}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Pozycje zamówienia</Text>
                {view.items.length === 0 ? (
                  <Text style={styles.mutedText}>brak danych</Text>
                ) : (
                  <View style={styles.itemsList}>
                    {view.items.map((item) => (
                      <View key={item.id} style={styles.itemRow}>
                        <View style={styles.headerMain}>
                          <Text style={styles.itemName}>{item.name}</Text>
                          <Text style={styles.metaText}>
                            {item.variant ? `${item.variant} | ` : ''}
                            Zamówiono: {item.qty} szt.
                            {item.qtyConfirmed !== null && item.qtyConfirmed !== item.qty
                              ? ` | Potwierdzono: ${item.qtyConfirmed} szt.`
                              : ''}
                          </Text>
                          <Text style={styles.metaText}>Cena szt.: {item.priceLabel}</Text>
                        </View>
                        <Text style={styles.itemTotal}>{item.lineTotalLabel}</Text>
                      </View>
                    ))}
                  </View>
                )}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Ocena sklepu</Text>

                {view.review ? (
                  <View style={styles.reviewBox}>
                    <Text style={styles.reviewRating}>
                      Twoja ocena: {view.review.rating} / 5
                    </Text>
                    <Text style={styles.mutedText}>
                      Dodano: {formatDateTimePl(view.review.created_at)}
                    </Text>
                    {view.review.comment ? (
                      <Text style={styles.bodyText}>{view.review.comment}</Text>
                    ) : null}
                  </View>
                ) : view.canReview ? (
                  <View style={styles.reviewForm}>
                    <Text style={styles.mutedText}>
                      Zamówienie zostało odebrane. Możesz ocenić obsługę i realizację w sklepie.
                    </Text>

                    <View style={styles.ratingRow}>
                      {RATING_OPTIONS.map((value) => {
                        const selected = rating === value;
                        return (
                          <Pressable
                            key={value}
                            accessibilityRole="button"
                            accessibilityState={{ selected }}
                            accessibilityLabel={`Ocena ${value} na 5`}
                            onPress={() => setRating(value)}
                            style={({ pressed }) => [
                              styles.ratingChip,
                              selected && styles.ratingChipSelected,
                              pressed && styles.pressed,
                            ]}>
                            <Text
                              style={[
                                styles.ratingChipText,
                                selected && styles.ratingChipTextSelected,
                              ]}>
                              {value}
                            </Text>
                          </Pressable>
                        );
                      })}
                    </View>

                    <TextField
                      label="Komentarz (opcjonalnie)"
                      value={reviewComment}
                      onChangeText={setReviewComment}
                      placeholder="np. Szybki odbiór i zdrowa obsada."
                    />

                    <PrimaryButton
                      label="Wyślij ocenę"
                      loading={submittingReview}
                      onPress={() => {
                        void handleSubmitReview();
                      }}
                    />
                  </View>
                ) : (
                  <Text style={styles.mutedText}>
                    {view.reviewBlockReason ??
                      'Ocenę sklepu można wystawić dopiero po odbiorze zamówienia.'}
                  </Text>
                )}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Dane sprzedawcy i odbioru</Text>
                <View style={styles.metaList}>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Sprzedawca</Text>
                    <Text style={styles.metaValue}>{view.sellerName}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>NIP</Text>
                    <Text style={styles.metaValue}>{view.sellerNip}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Adres</Text>
                    <Text style={styles.metaValue}>{view.sellerAddress}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>Telefon</Text>
                    <Text style={styles.metaValue}>{view.sellerPhone}</Text>
                  </View>
                  <View style={styles.metaRow}>
                    <Text style={styles.metaLabel}>E-mail</Text>
                    <Text style={styles.metaValue}>{view.sellerEmail}</Text>
                  </View>
                  {view.locationAddress ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Placówka</Text>
                      <Text style={styles.metaValue}>{view.locationAddress}</Text>
                    </View>
                  ) : null}
                  {view.locationOpeningHours ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Godziny otwarcia</Text>
                      <Text style={styles.metaValue}>{view.locationOpeningHours}</Text>
                    </View>
                  ) : null}
                  {view.deliveryAddressFormatted ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Adres dowozu</Text>
                      <Text style={styles.metaValue}>{view.deliveryAddressFormatted}</Text>
                    </View>
                  ) : null}
                  {view.shippingAddressFormatted ? (
                    <View style={styles.metaRow}>
                      <Text style={styles.metaLabel}>Adres wysyłki</Text>
                      <Text style={styles.metaValue}>{view.shippingAddressFormatted}</Text>
                    </View>
                  ) : null}
                </View>
                {view.sellerReturnPolicy ? (
                  <Text style={styles.mutedText}>Zwroty: {view.sellerReturnPolicy}</Text>
                ) : null}
              </View>

              {view.events.length > 0 ? (
                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Historia statusów</Text>
                  <View style={styles.eventsList}>
                    {view.events.map((ev, idx) => (
                      <View key={`${ev.toState}-${idx}`} style={styles.eventRow}>
                        <Text style={styles.eventLabel}>{ev.toStateLabel}</Text>
                        <Text style={styles.metaText}>{ev.occurredAtLabel}</Text>
                      </View>
                    ))}
                  </View>
                </View>
              ) : null}
            </>
          ) : null}
        </View>
      </ScrollView>
    </>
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
  bodyText: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  pickupCodeBox: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1.5,
    borderColor: Colors.accent,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    alignItems: 'center',
    gap: Spacing.xs,
  },
  pickupCodeLabel: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  pickupCodeValue: {
    color: Colors.text,
    fontSize: 36,
    lineHeight: 44,
    fontWeight: '700',
    letterSpacing: 4,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  pickupCodeHint: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    textAlign: 'center',
    fontFamily: FontFamily,
  },
  headerRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  headerMain: {
    flex: 1,
    gap: 2,
  },
  orderTitle: {
    color: Colors.text,
    fontSize: 19,
    lineHeight: 25,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  metaText: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  statusBadge: {
    borderWidth: 1,
    borderRadius: Radius.control,
    paddingVertical: 4,
    paddingHorizontal: Spacing.sm,
  },
  statusBadgeText: {
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  metaList: {
    gap: Spacing.xs,
  },
  metaRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.md,
    paddingVertical: Spacing.xs,
    borderBottomWidth: 1,
    borderBottomColor: Colors.border,
  },
  metaLabel: {
    color: Colors.textMuted,
    fontSize: 14,
    fontFamily: FontFamily,
  },
  metaValue: {
    flex: 1,
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    textAlign: 'right',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  metaValueBold: {
    flex: 1,
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    textAlign: 'right',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  actionsStack: {
    gap: Spacing.sm,
  },
  cancelBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.md,
  },
  itemsList: {
    gap: Spacing.sm,
  },
  itemRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    backgroundColor: Colors.surfaceSubtle,
  },
  itemName: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  itemTotal: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  reviewBox: {
    backgroundColor: Colors.successBg,
    borderWidth: 1,
    borderColor: Colors.successBorder,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  reviewRating: {
    color: Colors.success,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  reviewForm: {
    gap: Spacing.md,
  },
  ratingRow: {
    flexDirection: 'row',
    gap: Spacing.sm,
  },
  ratingChip: {
    flex: 1,
    minWidth: TouchTarget.min,
    minHeight: TouchTarget.min,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
    alignItems: 'center',
    justifyContent: 'center',
  },
  ratingChipSelected: {
    backgroundColor: Colors.accent,
    borderColor: Colors.accent,
  },
  ratingChipText: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  ratingChipTextSelected: {
    color: Colors.white,
  },
  eventsList: {
    gap: Spacing.xs,
  },
  eventRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
    paddingVertical: Spacing.xs,
    borderBottomWidth: 1,
    borderBottomColor: Colors.border,
  },
  eventLabel: {
    flex: 1,
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
