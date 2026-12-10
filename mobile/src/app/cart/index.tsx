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
  type SubmitCartResponse,
} from '@/lib/api';
import {
  buildSubmitCartPayload,
  computeCartTotalsWithFulfilment,
  createCartSubmitSession,
  createEmptyDeliveryAddress,
  createEmptyShippingAddress,
  filterDeliveryLocalities,
  formatDistanceKmPl,
  formatGroupDeliveryFromLabel,
  isDeliveryAddressEmpty,
  isRetryableCartSubmitError,
  isShippingAddressEmpty,
  mapApi422CartErrors,
  mapGroupFulfilmentOptions,
  resolveValidFulfilmentSelections,
  validateCartSubmitInput,
  type CartFulfilmentSelectionKey,
  type CartSubmitFieldErrors,
  type DeliveryAddressDraft,
  type ShippingAddressDraft,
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
  const {
    api,
    isAuthenticated,
    cartAddressMemory,
    rememberDeliveryAddress,
    rememberShippingAddress,
  } = useSession();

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
  const [selectedFulfilments, setSelectedFulfilments] = useState<
    Record<string, CartFulfilmentSelectionKey>
  >({});
  const [deliveryAddresses, setDeliveryAddresses] = useState<Record<string, DeliveryAddressDraft>>(
    {}
  );
  const [shippingAddresses, setShippingAddresses] = useState<Record<string, ShippingAddressDraft>>(
    {}
  );
  const [localityQueries, setLocalityQueries] = useState<Record<string, string>>({});

  const [phoneInput, setPhoneInput] = useState('');
  const [livingNoticeChecked, setLivingNoticeChecked] = useState(false);
  const [fieldErrors, setFieldErrors] = useState<CartSubmitFieldErrors>({});
  const [submitting, setSubmitting] = useState(false);
  const [hasPendingSubmitKey, setHasPendingSubmitKey] = useState(false);
  const [submitResult, setSubmitResult] = useState<SubmitCartResponse | null>(null);

  const invalidateSubmitKey = useCallback(() => {
    submitSessionRef.current.reset();
    setHasPendingSubmitKey(false);
  }, []);

  const clearFieldError = useCallback((key: string) => {
    setFieldErrors((prev) => {
      if (!(key in prev)) {
        return prev;
      }
      const next = { ...prev };
      delete next[key];
      return next;
    });
  }, []);

  const syncCartSelections = useCallback((nextCart: CartData) => {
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
          next[key] = group.default_payment_mode === 'online' ? 'online' : 'at_pickup';
        }
      }
      return next;
    });

    setSelectedFulfilments((prev) => resolveValidFulfilmentSelections(nextCart, prev));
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
        syncCartSelections(fetched);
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
    [api, isAuthenticated, syncCartSelections]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadCart(false);
      }
    }, [isAuthenticated, loadCart])
  );

  function handleSelectFulfilment(group: CartShopGroup, nextKey: CartFulfilmentSelectionKey) {
    const shopKey = String(group.shop_id);
    if ((selectedFulfilments[shopKey] ?? 'pickup') === nextKey) {
      return;
    }

    invalidateSubmitKey();
    setSelectedFulfilments((prev) => ({
      ...prev,
      [shopKey]: nextKey,
    }));
    clearFieldError(`fulfilment_methods.${shopKey}`);
    clearFieldError(`shipping_method_ids.${shopKey}`);

    if (nextKey === 'delivery') {
      setDeliveryAddresses((prev) => {
        if (!isDeliveryAddressEmpty(prev[shopKey])) {
          return prev;
        }
        const remembered = cartAddressMemory.delivery;
        if (!remembered) {
          return prev;
        }
        const availableLocalities = group.delivery.localities ?? [];
        const matchingLocality =
          remembered.locality_id !== null &&
          availableLocalities.some((loc) => loc.id === remembered.locality_id)
            ? remembered.locality_id
            : null;
        return {
          ...prev,
          [shopKey]: {
            locality_id: matchingLocality,
            street: remembered.street,
            postal_code: remembered.postal_code,
          },
        };
      });
    } else if (nextKey.startsWith('shipping:')) {
      setShippingAddresses((prev) => {
        if (!isShippingAddressEmpty(prev[shopKey])) {
          return prev;
        }
        const remembered = cartAddressMemory.shipping;
        if (!remembered) {
          return prev;
        }
        return {
          ...prev,
          [shopKey]: { ...remembered },
        };
      });
    }
  }

  function handleUpdateDeliveryAddress(
    shopKey: string,
    patch: Partial<DeliveryAddressDraft>,
    errorField: keyof DeliveryAddressDraft
  ) {
    invalidateSubmitKey();
    clearFieldError(`delivery_addresses.${shopKey}.${errorField}`);
    const nextAddress: DeliveryAddressDraft = {
      ...(deliveryAddresses[shopKey] ?? createEmptyDeliveryAddress()),
      ...patch,
    };
    setDeliveryAddresses((prev) => ({
      ...prev,
      [shopKey]: nextAddress,
    }));
    rememberDeliveryAddress(nextAddress);
  }

  function handleUpdateShippingAddress(
    shopKey: string,
    patch: Partial<ShippingAddressDraft>,
    errorField: keyof ShippingAddressDraft
  ) {
    invalidateSubmitKey();
    clearFieldError(`shipping_addresses.${shopKey}.${errorField}`);
    const nextAddress: ShippingAddressDraft = {
      ...(shippingAddresses[shopKey] ?? createEmptyShippingAddress()),
      ...patch,
    };
    setShippingAddresses((prev) => ({
      ...prev,
      [shopKey]: nextAddress,
    }));
    rememberShippingAddress(nextAddress);
  }

  async function handleUpdateQty(line: CartLineItem, nextQty: number) {
    setActionNotice(null);
    setBusyOfferId(line.offer_id);
    try {
      const updated =
        nextQty <= 0
          ? await api.removeCartItem(line.offer_id)
          : await api.updateCartItem(line.offer_id, nextQty);
      invalidateSubmitKey();
      setCart(updated);
      syncCartSelections(updated);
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
      invalidateSubmitKey();
      setCart(updated);
      syncCartSelections(updated);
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

    setFieldErrors({});
    setActionNotice(null);

    const validationErrors = validateCartSubmitInput({
      cart,
      phone: phoneInput,
      livingNoticeChecked,
      selectedFulfilments,
      deliveryAddresses,
      shippingAddresses,
    });

    if (Object.keys(validationErrors).length > 0) {
      setFieldErrors(validationErrors);
      setActionNotice({
        variant: 'error',
        message: 'Popraw zaznaczone pola przed wysłaniem zamówienia.',
      });
      return;
    }

    const payload = buildSubmitCartPayload({
      cart,
      phone: phoneInput,
      livingNoticeChecked,
      paymentModes,
      selectedFulfilments,
      deliveryAddresses,
      shippingAddresses,
    });

    for (const group of cart.groups) {
      const shopKey = String(group.shop_id);
      const selection = selectedFulfilments[shopKey] ?? 'pickup';
      if (selection === 'delivery' && deliveryAddresses[shopKey]) {
        rememberDeliveryAddress(deliveryAddresses[shopKey]);
      } else if (selection.startsWith('shipping:') && shippingAddresses[shopKey]) {
        rememberShippingAddress(shippingAddresses[shopKey]);
      }
    }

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
          const mapped = mapApi422CartErrors(error.fieldErrors);
          setFieldErrors(mapped.fields);
          if (mapped.bannerMessage) {
            setActionNotice({ variant: 'error', message: mapped.bannerMessage });
          } else if (Object.keys(mapped.fields).length > 0) {
            setActionNotice({
              variant: 'error',
              message: 'Popraw zaznaczone pola i spróbuj ponownie.',
            });
          } else {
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

  function renderFulfilmentSection(group: CartShopGroup) {
    const shopKey = String(group.shop_id);
    const options = mapGroupFulfilmentOptions(group);
    const selectedKey = selectedFulfilments[shopKey] ?? 'pickup';
    const selectedOption = options.find((opt) => opt.key === selectedKey) ?? options[0];
    const fulfilmentError =
      fieldErrors[`fulfilment_methods.${shopKey}`] ??
      fieldErrors[`shipping_method_ids.${shopKey}`] ??
      null;

    const deliveryAddr = deliveryAddresses[shopKey] ?? createEmptyDeliveryAddress();
    const shippingAddr = shippingAddresses[shopKey] ?? createEmptyShippingAddress();
    const localities = group.delivery.localities ?? [];
    const localityQuery = localityQueries[shopKey] ?? '';
    const filteredLocalities = filterDeliveryLocalities(
      localities,
      localityQuery,
      deliveryAddr.locality_id
    );
    const localityError = fieldErrors[`delivery_addresses.${shopKey}.locality_id`] ?? null;

    return (
      <View style={styles.fulfilmentSection}>
        <Text style={styles.fieldLabel}>Sposób dostawy w tym sklepie</Text>

        <View style={styles.fulfilmentOptionsList}>
          {options.map((option) => {
            const isSelected = selectedOption?.key === option.key;
            return (
              <Pressable
                key={option.key}
                accessibilityRole="radio"
                accessibilityState={{ checked: isSelected }}
                onPress={() => handleSelectFulfilment(group, option.key)}
                style={({ pressed }) => [
                  styles.fulfilmentOptionCard,
                  isSelected && styles.fulfilmentOptionCardSelected,
                  pressed && styles.pressed,
                ]}>
                <View style={styles.fulfilmentOptionRow}>
                  <View
                    style={[
                      styles.radioOuter,
                      isSelected && styles.radioOuterSelected,
                    ]}>
                    {isSelected ? <View style={styles.radioInner} /> : null}
                  </View>
                  <View style={styles.fulfilmentOptionBody}>
                    <View style={styles.fulfilmentOptionHeader}>
                      <Text
                        style={[
                          styles.fulfilmentOptionTitle,
                          isSelected && styles.fulfilmentOptionTitleSelected,
                        ]}>
                        {option.title}
                      </Text>
                      <Text
                        style={[
                          styles.fulfilmentOptionCost,
                          isSelected && styles.fulfilmentOptionTitleSelected,
                        ]}>
                        {option.costLabel}
                      </Text>
                    </View>
                    <Text style={styles.fulfilmentOptionMeta}>{option.subtitle}</Text>
                    {option.kind === 'delivery' || option.kind === 'shipping' ? (
                      <Text style={styles.fulfilmentOptionMeta}>
                        {option.freeReached
                          ? `Próg darmowej dostawy (${option.freeFromLabel}) osiągnięty.`
                          : `Próg darmowej dostawy: ${option.freeFromLabel}.`}
                      </Text>
                    ) : null}
                  </View>
                </View>
              </Pressable>
            );
          })}
        </View>

        {group.shipping.location_has_shipping && !group.shipping.all_shippable ? (
          <Banner
            variant="info"
            message={`Wysyłka kurierska niedostępna dla tego sklepu. Pozycje blokujące wysyłkę: ${
              group.shipping.non_shippable_items.length > 0
                ? group.shipping.non_shippable_items.join(', ')
                : 'brak danych'
            }.`}
          />
        ) : null}

        {fulfilmentError ? (
          <Text accessibilityRole="alert" style={styles.inlineErrorText}>
            {fulfilmentError}
          </Text>
        ) : null}

        {selectedOption?.kind === 'delivery' ? (
          <View style={styles.addressBox}>
            <Text style={styles.addressTitle}>Adres dowozu lokalnego</Text>

            <View style={styles.fieldBlock}>
              <Text style={styles.fieldLabel}>Miejscowość dostawy</Text>
              {localities.length === 0 ? (
                <Banner
                  variant="warning"
                  message="Brak miejscowości w zasięgu dowozu lokalnego tej placówki (brak danych)."
                />
              ) : (
                <>
                  <TextField
                    label="Wyszukaj miejscowość"
                    value={localityQuery}
                    onChangeText={(value) =>
                      setLocalityQueries((prev) => ({
                        ...prev,
                        [shopKey]: value,
                      }))
                    }
                    placeholder="Wpisz nazwę miejscowości"
                  />
                  {filteredLocalities.length === 0 ? (
                    <Text style={styles.mutedText}>
                      Brak pasujących miejscowości w zasięgu dowozu.
                    </Text>
                  ) : (
                    <View style={styles.localityList}>
                      {filteredLocalities.map((loc) => {
                        const locSelected = deliveryAddr.locality_id === loc.id;
                        return (
                          <Pressable
                            key={loc.id}
                            accessibilityRole="radio"
                            accessibilityState={{ checked: locSelected }}
                            onPress={() =>
                              handleUpdateDeliveryAddress(
                                shopKey,
                                { locality_id: loc.id },
                                'locality_id'
                              )
                            }
                            style={({ pressed }) => [
                              styles.localityRow,
                              locSelected && styles.localityRowSelected,
                              pressed && styles.pressed,
                            ]}>
                            <Text
                              style={[
                                styles.localityLabel,
                                locSelected && styles.localityLabelSelected,
                              ]}>
                              {displayOrMissing(loc.label || loc.name)}
                            </Text>
                            <Text style={styles.localityDistance}>
                              {formatDistanceKmPl(loc.distance_km)}
                            </Text>
                          </Pressable>
                        );
                      })}
                    </View>
                  )}
                </>
              )}
              {localityError ? (
                <Text accessibilityRole="alert" style={styles.inlineErrorText}>
                  {localityError}
                </Text>
              ) : null}
            </View>

            <TextField
              label="Ulica i numer budynku/mieszkania"
              value={deliveryAddr.street}
              onChangeText={(value) =>
                handleUpdateDeliveryAddress(shopKey, { street: value }, 'street')
              }
              placeholder="np. ul. Wodna 12/4"
              autoComplete="street-address"
              error={fieldErrors[`delivery_addresses.${shopKey}.street`] ?? null}
            />

            <TextField
              label="Kod pocztowy"
              value={deliveryAddr.postal_code}
              onChangeText={(value) =>
                handleUpdateDeliveryAddress(shopKey, { postal_code: value }, 'postal_code')
              }
              placeholder="00-000"
              autoComplete="postal-code"
              error={fieldErrors[`delivery_addresses.${shopKey}.postal_code`] ?? null}
            />
          </View>
        ) : null}

        {selectedOption?.kind === 'shipping' ? (
          <View style={styles.addressBox}>
            <Text style={styles.addressTitle}>Adres do wysyłki kurierskiej</Text>

            <TextField
              label="Imię i nazwisko odbiorcy"
              value={shippingAddr.recipient_name}
              onChangeText={(value) =>
                handleUpdateShippingAddress(shopKey, { recipient_name: value }, 'recipient_name')
              }
              placeholder="np. Jan Kowalski"
              autoComplete="name"
              error={fieldErrors[`shipping_addresses.${shopKey}.recipient_name`] ?? null}
            />

            <TextField
              label="Ulica i numer budynku/mieszkania"
              value={shippingAddr.street}
              onChangeText={(value) =>
                handleUpdateShippingAddress(shopKey, { street: value }, 'street')
              }
              placeholder="np. ul. Morska 5/2"
              autoComplete="street-address"
              error={fieldErrors[`shipping_addresses.${shopKey}.street`] ?? null}
            />

            <TextField
              label="Kod pocztowy"
              value={shippingAddr.postal_code}
              onChangeText={(value) =>
                handleUpdateShippingAddress(shopKey, { postal_code: value }, 'postal_code')
              }
              placeholder="00-000"
              autoComplete="postal-code"
              error={fieldErrors[`shipping_addresses.${shopKey}.postal_code`] ?? null}
            />

            <TextField
              label="Miasto"
              value={shippingAddr.city}
              onChangeText={(value) =>
                handleUpdateShippingAddress(shopKey, { city: value }, 'city')
              }
              placeholder="np. Gdańsk"
              error={fieldErrors[`shipping_addresses.${shopKey}.city`] ?? null}
            />

            <TextField
              label="Telefon dla kuriera"
              value={shippingAddr.phone}
              onChangeText={(value) =>
                handleUpdateShippingAddress(shopKey, { phone: value }, 'phone')
              }
              placeholder="np. +48 500 600 700"
              keyboardType="phone-pad"
              autoComplete="tel"
              error={fieldErrors[`shipping_addresses.${shopKey}.phone`] ?? null}
            />
          </View>
        ) : null}
      </View>
    );
  }

  const cartTotals = cart ? computeCartTotalsWithFulfilment(cart, selectedFulfilments) : null;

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
                  Status: {displayOrMissing(ord.state_label)} | Dostawa:{' '}
                  {displayOrMissing(ord.fulfilment_method_label)} | Kwota:{' '}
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
            <Text style={styles.mutedText}>Wczytywanie koszyka...</Text>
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
              const shopKey = String(group.shop_id);
              const threshold = group.free_delivery_threshold;
              const deliveryFromText = formatGroupDeliveryFromLabel(group);
              const selectedFulfilment = selectedFulfilments[shopKey] ?? 'pickup';
              const requiresOnlineForFulfilment = selectedFulfilment !== 'pickup';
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

                  {!group.mixed ? renderFulfilmentSection(group) : null}

                  {requiresOnlineForFulfilment ? (
                    <Text style={styles.mutedText}>
                      Płatność w tym sklepie: online (wymagana dla wybranego sposobu dostawy).
                    </Text>
                  ) : group.can_online && group.can_at_pickup ? (
                    <View style={styles.fieldBlock}>
                      <Text style={styles.fieldLabel}>Sposób płatności w tym sklepie</Text>
                      <ChoiceChipGroup
                        options={PAYMENT_MODE_OPTIONS}
                        selected={paymentModes[shopKey] ?? 'at_pickup'}
                        onSelect={(mode) => {
                          invalidateSubmitKey();
                          setPaymentModes((prev) => ({
                            ...prev,
                            [shopKey]: mode,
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

              {cartTotals ? (
                <View style={styles.totalsBlock}>
                  <View style={styles.summaryRow}>
                    <Text style={styles.mutedText}>Pozycji w koszyku: {cart.items_count}</Text>
                    <Text style={styles.subtotalText}>{cartTotals.itemsTotalLabel}</Text>
                  </View>
                  <View style={styles.summaryRow}>
                    <Text style={styles.mutedText}>Wybrana dostawa</Text>
                    <Text style={styles.subtotalText}>{cartTotals.deliveryFeesTotalLabel}</Text>
                  </View>
                  <View style={styles.summaryTotalRow}>
                    <Text style={styles.fieldLabel}>Łącznie z dostawą</Text>
                    <Text style={styles.grandTotal}>{cartTotals.grandTotalLabel}</Text>
                  </View>
                </View>
              ) : null}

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
                  invalidateSubmitKey();
                  setPhoneInput(value);
                  clearFieldError('phone');
                }}
                placeholder="np. +48 500 600 700"
                keyboardType="phone-pad"
                autoComplete="tel"
                error={fieldErrors.phone ?? null}
              />

              {cart.needs_living_notice ? (
                <CheckboxField
                  checked={livingNoticeChecked}
                  onToggle={() => {
                    invalidateSubmitKey();
                    setLivingNoticeChecked((prev) => !prev);
                    clearFieldError('living_notice');
                  }}
                  label={
                    cart.withdrawal_notice.text.trim() !== ''
                      ? cart.withdrawal_notice.text
                      : 'Potwierdzam zapoznanie się z informacją o braku prawa odstąpienia dla żywych zwierząt.'
                  }
                  error={fieldErrors.living_notice ?? null}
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
                    hasPendingSubmitKey ? 'Ponów wysyłkę zamówienia' : 'Wyślij zamówienie'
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
  fulfilmentSection: {
    gap: Spacing.sm,
    paddingTop: Spacing.sm,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  fulfilmentOptionsList: {
    gap: Spacing.sm,
  },
  fulfilmentOptionCard: {
    minHeight: TouchTarget.min,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    borderRadius: Radius.control,
    backgroundColor: Colors.surface,
    padding: Spacing.md,
    justifyContent: 'center',
  },
  fulfilmentOptionCardSelected: {
    borderColor: Colors.accent,
    backgroundColor: Colors.accentSoftBg,
  },
  fulfilmentOptionRow: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  radioOuter: {
    width: 20,
    height: 20,
    borderRadius: 10,
    borderWidth: 1.5,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: 2,
  },
  radioOuterSelected: {
    borderColor: Colors.accent,
  },
  radioInner: {
    width: 10,
    height: 10,
    borderRadius: 5,
    backgroundColor: Colors.accent,
  },
  fulfilmentOptionBody: {
    flex: 1,
    gap: 2,
  },
  fulfilmentOptionHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  fulfilmentOptionTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  fulfilmentOptionTitleSelected: {
    color: Colors.accent,
  },
  fulfilmentOptionCost: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  fulfilmentOptionMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  addressBox: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    backgroundColor: Colors.surfaceSubtle,
    padding: Spacing.md,
    gap: Spacing.md,
  },
  addressTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  localityList: {
    gap: Spacing.xs,
  },
  localityRow: {
    minHeight: TouchTarget.min,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    borderRadius: Radius.control,
    backgroundColor: Colors.surface,
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
  },
  localityRowSelected: {
    borderColor: Colors.accent,
    backgroundColor: Colors.accentSoftBg,
  },
  localityLabel: {
    flex: 1,
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  localityLabelSelected: {
    color: Colors.accent,
    fontWeight: '600',
  },
  localityDistance: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  inlineErrorText: {
    color: Colors.danger,
    fontSize: 13,
    lineHeight: 18,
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
  totalsBlock: {
    gap: Spacing.xs,
  },
  summaryRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
  },
  summaryTotalRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
    paddingTop: Spacing.xs,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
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
