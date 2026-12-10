import {
  ApiRequestError,
  type CartData,
  type CartDeliveryAddressInput,
  type CartDeliveryLocality,
  type CartLineItem,
  type CartShippingAddressInput,
  type CartShopGroup,
  type OrderDetail,
  type OrderEventRow,
  type OrderItemRow,
  type OrderReviewItem,
  type OrderSummary,
  type PlanSummary,
  type PrivacyExportData,
  type SubmitCartPayload,
  type SubmitCartResponse,
} from '@/lib/api';
import { mapSizeBandLabel, mapVolumeLabel } from '@/lib/aquarium';
import { generateUuidV4 } from '@/lib/outbox';
import { displayOrMissing, formatDateTimePl } from '@/lib/plan';
import { formatPriceGroszePl, isValidEan13 } from '@/lib/supplies';

export type OrderTone = 'info' | 'warning' | 'success' | 'danger';

export function isRetryableCartSubmitError(error: unknown): boolean {
  if (!(error instanceof ApiRequestError)) {
    return true;
  }
  return (
    error.status === 0 ||
    error.status === 408 ||
    error.status === 429 ||
    error.status >= 500
  );
}

export type CartFulfilmentSelectionKey = 'pickup' | 'delivery' | `shipping:${number}`;

export type CartFulfilmentOptionKind = 'pickup' | 'delivery' | 'shipping';

export type CartFulfilmentOptionView = {
  key: CartFulfilmentSelectionKey;
  kind: CartFulfilmentOptionKind;
  shippingMethodId: number | null;
  title: string;
  subtitle: string;
  feeGrosze: number | null;
  effectiveFeeGrosze: number | null;
  freeFromGrosze: number | null;
  costLabel: string;
  baseFeeLabel: string;
  freeFromLabel: string;
  freeReached: boolean;
  requiresOnlinePayment: boolean;
  requiresAddress: boolean;
};

export type CartTotalsView = {
  itemsTotalGrosze: number;
  itemsTotalLabel: string;
  deliveryFeesTotalGrosze: number | null;
  deliveryFeesTotalLabel: string;
  grandTotalGrosze: number | null;
  grandTotalLabel: string;
};

export type DeliveryAddressDraft = {
  locality_id: number | null;
  street: string;
  postal_code: string;
};

export type ShippingAddressDraft = {
  recipient_name: string;
  street: string;
  postal_code: string;
  city: string;
  phone: string;
};

export type SessionCartAddressMemory = {
  delivery: DeliveryAddressDraft | null;
  shipping: ShippingAddressDraft | null;
};

export type CartSubmitFieldErrors = Record<string, string>;

const PHONE_REGEX = /^[0-9 +()-]{7,32}$/;
const POSTAL_CODE_REGEX = /^\d{2}-\d{3}$/;

function finiteNumberOrNull(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

export function normalizePostalCodeInput(raw: string): string {
  const trimmed = raw.trim();
  const digits = trimmed.replace(/\s+/g, '');
  if (/^\d{5}$/.test(digits)) {
    return `${digits.slice(0, 2)}-${digits.slice(2, 5)}`;
  }
  return trimmed;
}

export function createEmptyDeliveryAddress(): DeliveryAddressDraft {
  return {
    locality_id: null,
    street: '',
    postal_code: '',
  };
}

export function createEmptyShippingAddress(): ShippingAddressDraft {
  return {
    recipient_name: '',
    street: '',
    postal_code: '',
    city: '',
    phone: '',
  };
}

export function isDeliveryAddressEmpty(address?: DeliveryAddressDraft | null): boolean {
  if (!address) {
    return true;
  }
  return (
    address.locality_id === null &&
    address.street.trim() === '' &&
    address.postal_code.trim() === ''
  );
}

export function isShippingAddressEmpty(address?: ShippingAddressDraft | null): boolean {
  if (!address) {
    return true;
  }
  return (
    address.recipient_name.trim() === '' &&
    address.street.trim() === '' &&
    address.postal_code.trim() === '' &&
    address.city.trim() === '' &&
    address.phone.trim() === ''
  );
}

export function formatDistanceKmPl(distanceKm?: number | null): string {
  if (typeof distanceKm !== 'number' || !Number.isFinite(distanceKm) || distanceKm < 0) {
    return 'brak danych';
  }
  const rounded = Math.round(distanceKm * 10) / 10;
  const formatted = Number.isInteger(rounded)
    ? String(rounded)
    : rounded.toFixed(1).replace('.', ',');
  return `${formatted}\u00A0km`;
}

function foldPolishText(raw: string): string {
  return raw
    .trim()
    .toLowerCase()
    .replace(/ł/g, 'l')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '');
}

export function filterDeliveryLocalities(
  localities: readonly CartDeliveryLocality[] | undefined,
  query: string,
  selectedLocalityId: number | null = null,
  limit = 12
): CartDeliveryLocality[] {
  const source = Array.isArray(localities) ? localities : [];
  const foldedQuery = foldPolishText(query);
  const filtered =
    foldedQuery === ''
      ? source
      : source.filter((item) => {
          const nameKey = foldPolishText(item.name);
          const labelKey = foldPolishText(item.label);
          return nameKey.includes(foldedQuery) || labelKey.includes(foldedQuery);
        });

  const sliced = filtered.slice(0, limit);
  if (selectedLocalityId !== null && !sliced.some((item) => item.id === selectedLocalityId)) {
    const selected = source.find((item) => item.id === selectedLocalityId);
    if (selected) {
      return [selected, ...sliced.slice(0, Math.max(0, limit - 1))];
    }
  }
  return sliced;
}

export function mapGroupFulfilmentOptions(group: CartShopGroup): CartFulfilmentOptionView[] {
  const locationParts = [group.location_name, group.location_address, group.location_city].filter(
    (part): part is string => typeof part === 'string' && part.trim() !== ''
  );

  const options: CartFulfilmentOptionView[] = [
    {
      key: 'pickup',
      kind: 'pickup',
      shippingMethodId: null,
      title: 'Odbiór osobisty',
      subtitle: locationParts.length > 0 ? locationParts.join(', ') : 'brak danych',
      feeGrosze: 0,
      effectiveFeeGrosze: 0,
      freeFromGrosze: null,
      costLabel: formatPriceGroszePl(0),
      baseFeeLabel: formatPriceGroszePl(0),
      freeFromLabel: 'brak danych',
      freeReached: false,
      requiresOnlinePayment: Boolean(group.in_stock),
      requiresAddress: false,
    },
  ];

  if (group.delivery?.offers_delivery) {
    const feeGrosze = finiteNumberOrNull(group.delivery.fee_grosze);
    const effectiveFeeGrosze = finiteNumberOrNull(group.delivery.effective_fee_grosze);
    const freeFromGrosze = finiteNumberOrNull(group.delivery.free_from_grosze);
    const radiusKm = finiteNumberOrNull(group.delivery.radius_km);
    const radiusSubtitle =
      radiusKm !== null && radiusKm > 0
        ? `Zasięg: do ${radiusKm}\u00A0km od ${displayOrMissing(group.location_city)}`
        : 'Zasięg: brak danych';

    options.push({
      key: 'delivery',
      kind: 'delivery',
      shippingMethodId: null,
      title: 'Dowóz lokalny',
      subtitle: radiusSubtitle,
      feeGrosze,
      effectiveFeeGrosze,
      freeFromGrosze,
      costLabel:
        effectiveFeeGrosze === null
          ? 'brak danych'
          : effectiveFeeGrosze === 0
            ? `darmowy (${formatPriceGroszePl(0)})`
            : formatPriceGroszePl(effectiveFeeGrosze),
      baseFeeLabel: formatPriceGroszePl(feeGrosze),
      freeFromLabel: formatPriceGroszePl(freeFromGrosze),
      freeReached:
        effectiveFeeGrosze === 0 && freeFromGrosze !== null && (feeGrosze ?? 0) > 0,
      requiresOnlinePayment: true,
      requiresAddress: true,
    });
  }

  if (group.shipping?.offers_shipping && Array.isArray(group.shipping.options)) {
    for (const shippingOpt of group.shipping.options) {
      const feeGrosze = finiteNumberOrNull(shippingOpt.fee_grosze);
      const effectiveFeeGrosze = finiteNumberOrNull(shippingOpt.effective_fee_grosze);
      const freeFromGrosze = finiteNumberOrNull(shippingOpt.free_from_grosze);

      options.push({
        key: `shipping:${shippingOpt.id}`,
        kind: 'shipping',
        shippingMethodId: shippingOpt.id,
        title: `Wysyłka: ${displayOrMissing(shippingOpt.name)}`,
        subtitle: 'Wysyłka kurierska (wymagana płatność online)',
        feeGrosze,
        effectiveFeeGrosze,
        freeFromGrosze,
        costLabel:
          effectiveFeeGrosze === null
            ? 'brak danych'
            : effectiveFeeGrosze === 0
              ? `darmowa (${formatPriceGroszePl(0)})`
              : formatPriceGroszePl(effectiveFeeGrosze),
        baseFeeLabel: formatPriceGroszePl(feeGrosze),
        freeFromLabel: formatPriceGroszePl(freeFromGrosze),
        freeReached:
          effectiveFeeGrosze === 0 && freeFromGrosze !== null && (feeGrosze ?? 0) > 0,
        requiresOnlinePayment: true,
        requiresAddress: true,
      });
    }
  }

  return options;
}

export function resolveValidFulfilmentSelections(
  cart: Pick<CartData, 'groups'>,
  previous: Record<string, CartFulfilmentSelectionKey>
): Record<string, CartFulfilmentSelectionKey> {
  const next: Record<string, CartFulfilmentSelectionKey> = {};
  for (const group of cart.groups) {
    const key = String(group.shop_id);
    const options = mapGroupFulfilmentOptions(group);
    const existing = previous[key];
    if (existing && options.some((opt) => opt.key === existing)) {
      next[key] = existing;
    } else {
      next[key] = 'pickup';
    }
  }
  return next;
}

export function computeCartTotalsWithFulfilment(
  cart: Pick<CartData, 'total_grosze' | 'groups'>,
  selectedFulfilments: Record<string, CartFulfilmentSelectionKey>
): CartTotalsView {
  let deliverySum = 0;
  let hasMissingFee = false;

  for (const group of cart.groups) {
    const options = mapGroupFulfilmentOptions(group);
    const key = selectedFulfilments[String(group.shop_id)] ?? 'pickup';
    const matched = options.find((opt) => opt.key === key) ?? options[0];
    if (!matched || matched.effectiveFeeGrosze === null) {
      hasMissingFee = true;
    } else {
      deliverySum += matched.effectiveFeeGrosze;
    }
  }

  const itemsTotalGrosze = cart.total_grosze;
  const deliveryFeesTotalGrosze = hasMissingFee ? null : deliverySum;
  const grandTotalGrosze =
    hasMissingFee || !Number.isFinite(itemsTotalGrosze)
      ? null
      : itemsTotalGrosze + deliverySum;

  return {
    itemsTotalGrosze,
    itemsTotalLabel: formatPriceGroszePl(itemsTotalGrosze),
    deliveryFeesTotalGrosze,
    deliveryFeesTotalLabel: formatPriceGroszePl(deliveryFeesTotalGrosze),
    grandTotalGrosze,
    grandTotalLabel: formatPriceGroszePl(grandTotalGrosze),
  };
}

export function validateCartSubmitInput(params: {
  cart: Pick<CartData, 'groups' | 'needs_living_notice'>;
  phone: string;
  livingNoticeChecked: boolean;
  selectedFulfilments: Record<string, CartFulfilmentSelectionKey>;
  deliveryAddresses: Record<string, DeliveryAddressDraft>;
  shippingAddresses: Record<string, ShippingAddressDraft>;
}): CartSubmitFieldErrors {
  const errors: CartSubmitFieldErrors = {};
  const trimmedPhone = params.phone.trim();

  if (trimmedPhone === '') {
    errors.phone = 'Podaj numer telefonu.';
  } else if (!PHONE_REGEX.test(trimmedPhone)) {
    errors.phone = 'Podaj numer telefonu (cyfry, spacje, + i -).';
  }

  if (params.cart.needs_living_notice && !params.livingNoticeChecked) {
    errors.living_notice =
      'Potwierdź zapoznanie się z informacją o braku prawa odstąpienia dla żywych zwierząt.';
  }

  for (const group of params.cart.groups) {
    const shopKey = String(group.shop_id);
    const selection = params.selectedFulfilments[shopKey] ?? 'pickup';
    const options = mapGroupFulfilmentOptions(group);
    const matched = options.find((opt) => opt.key === selection);

    if (!matched) {
      errors[`fulfilment_methods.${shopKey}`] =
        'Wybrany sposób dostawy nie jest już dostępny dla tego sklepu.';
      continue;
    }

    if (matched.kind === 'delivery') {
      const addr = params.deliveryAddresses[shopKey] ?? createEmptyDeliveryAddress();
      const street = addr.street.trim();
      const postal = normalizePostalCodeInput(addr.postal_code);

      if (addr.locality_id === null || addr.locality_id <= 0) {
        errors[`delivery_addresses.${shopKey}.locality_id`] =
          'Wybierz miejscowość dostawy z listy.';
      }
      if (street.length < 2 || street.length > 255) {
        errors[`delivery_addresses.${shopKey}.street`] =
          'Podaj ulicę i numer domu lub mieszkania (od 2 do 255 znaków).';
      }
      if (!POSTAL_CODE_REGEX.test(postal)) {
        errors[`delivery_addresses.${shopKey}.postal_code`] =
          'Podaj kod pocztowy w formacie 00-000.';
      }
    } else if (matched.kind === 'shipping') {
      const addr = params.shippingAddresses[shopKey] ?? createEmptyShippingAddress();
      const recipientName = addr.recipient_name.trim();
      const street = addr.street.trim();
      const postal = normalizePostalCodeInput(addr.postal_code);
      const city = addr.city.trim();
      const shippingPhone = addr.phone.trim();

      if (recipientName.length < 2 || recipientName.length > 120) {
        errors[`shipping_addresses.${shopKey}.recipient_name`] =
          'Podaj imię i nazwisko odbiorcy (od 2 do 120 znaków).';
      }
      if (street.length < 2 || street.length > 255) {
        errors[`shipping_addresses.${shopKey}.street`] =
          'Podaj ulicę i numer domu lub mieszkania (od 2 do 255 znaków).';
      }
      if (!POSTAL_CODE_REGEX.test(postal)) {
        errors[`shipping_addresses.${shopKey}.postal_code`] =
          'Podaj kod pocztowy w formacie 00-000.';
      }
      if (city.length < 2 || city.length > 120) {
        errors[`shipping_addresses.${shopKey}.city`] =
          'Podaj miejscowość dostawy (od 2 do 120 znaków).';
      }
      if (!PHONE_REGEX.test(shippingPhone)) {
        errors[`shipping_addresses.${shopKey}.phone`] =
          'Podaj poprawny numer telefonu do dostawy.';
      }
    }
  }

  return errors;
}

export function buildSubmitCartPayload(params: {
  cart: Pick<CartData, 'groups' | 'needs_living_notice'>;
  phone: string;
  livingNoticeChecked: boolean;
  paymentModes: Record<string, 'online' | 'at_pickup'>;
  selectedFulfilments: Record<string, CartFulfilmentSelectionKey>;
  deliveryAddresses: Record<string, DeliveryAddressDraft>;
  shippingAddresses: Record<string, ShippingAddressDraft>;
}): SubmitCartPayload {
  const resolvedPaymentModes: Record<string, 'online' | 'at_pickup'> = {};
  const fulfilmentMethods: Record<string, string> = {};
  const shippingMethodIds: Record<string, number> = {};
  const deliveryAddressesPayload: Record<string, CartDeliveryAddressInput> = {};
  const shippingAddressesPayload: Record<string, CartShippingAddressInput> = {};

  for (const group of params.cart.groups) {
    const shopKey = String(group.shop_id);
    const selection = params.selectedFulfilments[shopKey] ?? 'pickup';

    if (selection === 'delivery') {
      fulfilmentMethods[shopKey] = 'delivery';
      resolvedPaymentModes[shopKey] = 'online';
      const addr = params.deliveryAddresses[shopKey] ?? createEmptyDeliveryAddress();
      deliveryAddressesPayload[shopKey] = {
        locality_id: addr.locality_id ?? 0,
        street: addr.street.trim(),
        postal_code: normalizePostalCodeInput(addr.postal_code),
      };
    } else if (selection.startsWith('shipping:')) {
      const parsedId = Number.parseInt(selection.slice('shipping:'.length), 10);
      fulfilmentMethods[shopKey] = 'shipping';
      resolvedPaymentModes[shopKey] = 'online';
      if (Number.isFinite(parsedId) && parsedId > 0) {
        shippingMethodIds[shopKey] = parsedId;
      }
      const addr = params.shippingAddresses[shopKey] ?? createEmptyShippingAddress();
      shippingAddressesPayload[shopKey] = {
        recipient_name: addr.recipient_name.trim(),
        street: addr.street.trim(),
        postal_code: normalizePostalCodeInput(addr.postal_code),
        city: addr.city.trim(),
        phone: addr.phone.trim(),
      };
    } else {
      fulfilmentMethods[shopKey] = 'pickup';
      resolvedPaymentModes[shopKey] = group.in_stock
        ? 'online'
        : (params.paymentModes[shopKey] ??
            (group.default_payment_mode === 'online' ? 'online' : 'at_pickup'));
    }
  }

  const payload: SubmitCartPayload = {
    phone: params.phone.trim(),
    living_notice: params.cart.needs_living_notice ? params.livingNoticeChecked : false,
    payment_modes: resolvedPaymentModes,
    fulfilment_methods: fulfilmentMethods,
  };

  if (Object.keys(shippingMethodIds).length > 0) {
    payload.shipping_method_ids = shippingMethodIds;
  }
  if (Object.keys(deliveryAddressesPayload).length > 0) {
    payload.delivery_addresses = deliveryAddressesPayload;
  }
  if (Object.keys(shippingAddressesPayload).length > 0) {
    payload.shipping_addresses = shippingAddressesPayload;
  }

  return payload;
}

export function mapApi422CartErrors(fieldErrors: Record<string, string[]>): {
  fields: CartSubmitFieldErrors;
  bannerMessage: string | null;
} {
  const fields: CartSubmitFieldErrors = {};
  const bannerMessages: string[] = [];

  for (const [key, messages] of Object.entries(fieldErrors)) {
    const first = messages[0];
    if (!first) {
      continue;
    }
    if (
      key === 'phone' ||
      key === 'living_notice' ||
      key.startsWith('fulfilment_methods.') ||
      key.startsWith('shipping_method_ids.') ||
      key.startsWith('delivery_addresses.') ||
      key.startsWith('shipping_addresses.')
    ) {
      fields[key] = first;
    } else {
      bannerMessages.push(first);
    }
  }

  return {
    fields,
    bannerMessage: bannerMessages[0] ?? null,
  };
}

export function buildCartSubmitFingerprint(
  cart: Pick<CartData, 'groups'>,
  payload: SubmitCartPayload
): string {
  const normalizedItems = cart.groups
    .flatMap((group) => group.items)
    .map((line) => ({
      offer_id: line.offer_id,
      qty: line.qty,
      price_seen_grosze: line.price_seen_grosze,
    }))
    .sort((a, b) => a.offer_id - b.offer_id);

  const normalizedPaymentModes = Object.entries(payload.payment_modes ?? {})
    .sort(([a], [b]) => a.localeCompare(b));
  const normalizedFulfilment = Object.entries(payload.fulfilment_methods ?? {})
    .sort(([a], [b]) => a.localeCompare(b));
  const normalizedShippingIds = Object.entries(payload.shipping_method_ids ?? {})
    .sort(([a], [b]) => a.localeCompare(b));
  const normalizedDeliveryAddresses = Object.entries(payload.delivery_addresses ?? {})
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([shopId, addr]) => [
      shopId,
      {
        locality_id: addr.locality_id,
        street: addr.street.trim(),
        postal_code: normalizePostalCodeInput(addr.postal_code),
      },
    ]);
  const normalizedShippingAddresses = Object.entries(payload.shipping_addresses ?? {})
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([shopId, addr]) => [
      shopId,
      {
        recipient_name: addr.recipient_name.trim(),
        street: addr.street.trim(),
        postal_code: normalizePostalCodeInput(addr.postal_code),
        city: addr.city.trim(),
        phone: addr.phone.trim(),
      },
    ]);

  return JSON.stringify({
    items: normalizedItems,
    phone: payload.phone.trim(),
    living_notice: Boolean(payload.living_notice),
    invoice_requested: Boolean(payload.invoice_requested),
    buyer_nip: payload.buyer_nip?.trim() ?? '',
    company_name: payload.company_name?.trim() ?? '',
    company_address: payload.company_address?.trim() ?? '',
    payment_modes: normalizedPaymentModes,
    fulfilment_methods: normalizedFulfilment,
    shipping_method_ids: normalizedShippingIds,
    delivery_addresses: normalizedDeliveryAddresses,
    shipping_addresses: normalizedShippingAddresses,
  });
}

export type CartSubmitSender = (
  payload: SubmitCartPayload,
  idempotencyKey: string
) => Promise<SubmitCartResponse>;

export type CartSubmitSessionOptions = {
  generateId?: () => string;
};

/**
 * Zarządza kluczem Idempotency-Key dla wysyłki koszyka:
 * trzyma ten sam klucz aż do potwierdzenia z serwera i ponawia nim po błędzie sieci / 5xx.
 */
export function createCartSubmitSession(options: CartSubmitSessionOptions = {}) {
  const generateId = options.generateId ?? (() => generateUuidV4());
  let pendingKey: string | null = null;
  let pendingFingerprint: string | null = null;

  function resolveKey(cart: Pick<CartData, 'groups'>, payload: SubmitCartPayload): string {
    const fingerprint = buildCartSubmitFingerprint(cart, payload);
    if (pendingKey !== null && pendingFingerprint === fingerprint) {
      return pendingKey;
    }
    const nextKey = generateId();
    pendingKey = nextKey;
    pendingFingerprint = fingerprint;
    return nextKey;
  }

  async function submit(
    cart: Pick<CartData, 'groups'>,
    payload: SubmitCartPayload,
    sender: CartSubmitSender
  ): Promise<{ key: string; response: SubmitCartResponse }> {
    const key = resolveKey(cart, payload);
    try {
      const response = await sender(payload, key);
      pendingKey = null;
      pendingFingerprint = null;
      return { key, response };
    } catch (error) {
      if (!isRetryableCartSubmitError(error)) {
        pendingKey = null;
        pendingFingerprint = null;
      }
      throw error;
    }
  }

  function reset() {
    pendingKey = null;
    pendingFingerprint = null;
  }

  function getPendingKey(): string | null {
    return pendingKey;
  }

  return {
    submit,
    reset,
    getPendingKey,
  };
}

export type CartSubmitSession = ReturnType<typeof createCartSubmitSession>;

export function extractChangedPriceLines(cart: CartData | null): CartLineItem[] {
  if (!cart) {
    return [];
  }
  const changed: CartLineItem[] = [];
  for (const group of cart.groups) {
    for (const line of group.items) {
      if (line.price_changed || line.price_grosze !== line.price_seen_grosze) {
        changed.push(line);
      }
    }
  }
  return changed;
}

export function formatGroupDeliveryFromLabel(group: CartShopGroup): string {
  const fees: number[] = [];
  if (group.delivery.offers_delivery) {
    fees.push(group.delivery.effective_fee_grosze);
  }
  if (group.shipping.offers_shipping) {
    for (const option of group.shipping.options) {
      fees.push(option.effective_fee_grosze);
    }
  }
  if (fees.length === 0) {
    return 'Odbiór osobisty w sklepie';
  }
  const minFee = Math.min(...fees);
  if (minFee <= 0) {
    return 'Darmowa dostawa';
  }
  return `Dostawa od ${formatPriceGroszePl(minFee)}`;
}

export function mapOrderStateTone(state?: string | null): OrderTone {
  switch (state) {
    case 'ready':
    case 'picked_up':
    case 'paid':
      return 'success';
    case 'awaiting_customer':
    case 'new':
    case 'confirmed':
    case 'preparing':
      return 'warning';
    case 'rejected':
    case 'closed':
      return 'danger';
    default:
      return 'info';
  }
}

export function formatPickupCodeDisplay(code?: string | null): string | null {
  if (typeof code !== 'string') {
    return null;
  }
  const trimmed = code.trim();
  if (trimmed === '') {
    return null;
  }
  if (/^\d{6}$/.test(trimmed)) {
    return `${trimmed.slice(0, 3)} ${trimmed.slice(3, 6)}`;
  }
  return trimmed;
}

export type OrderSummaryView = {
  id: number;
  publicId: string;
  shopName: string;
  locationLabel: string;
  state: string;
  stateLabel: string;
  stateTone: OrderTone;
  paymentModeLabel: string;
  fulfilmentModeLabel: string;
  fulfilmentMethodLabel: string;
  totalGrosze: number;
  totalLabel: string;
  deliveryFeeGrosze: number;
  deliveryFeeLabel: string;
  shippingFeeGrosze: number;
  shippingFeeLabel: string;
  paidGrosze: number;
  paidLabel: string;
  ean13: string | null;
  hasValidEan13: boolean;
  pickupCode: string | null;
  pickupCodeDisplay: string | null;
  canClose: boolean;
  createdAtLabel: string;
  pickupDueAtLabel: string | null;
};

export function mapOrderSummaryView(order: OrderSummary): OrderSummaryView {
  const ean13 =
    typeof order.ean13 === 'string' && order.ean13.trim() !== '' ? order.ean13.trim() : null;
  const pickupCode =
    typeof order.pickup_code === 'string' && order.pickup_code.trim() !== ''
      ? order.pickup_code.trim()
      : null;

  const locationParts = [order.location_name, order.location_city].filter(
    (part): part is string => typeof part === 'string' && part.trim() !== ''
  );

  return {
    id: order.id,
    publicId: displayOrMissing(order.public_id),
    shopName: displayOrMissing(order.shop_name),
    locationLabel: locationParts.length > 0 ? locationParts.join(', ') : 'brak danych',
    state: order.state,
    stateLabel: displayOrMissing(order.state_label),
    stateTone: mapOrderStateTone(order.state),
    paymentModeLabel: displayOrMissing(order.payment_mode_label),
    fulfilmentModeLabel: displayOrMissing(order.fulfilment_mode_label),
    fulfilmentMethodLabel: displayOrMissing(order.fulfilment_method_label),
    totalGrosze: order.total_grosze,
    totalLabel: formatPriceGroszePl(order.total_grosze),
    deliveryFeeGrosze: order.delivery_fee_grosze,
    deliveryFeeLabel: formatPriceGroszePl(order.delivery_fee_grosze),
    shippingFeeGrosze: order.shipping_fee_grosze,
    shippingFeeLabel: formatPriceGroszePl(order.shipping_fee_grosze),
    paidGrosze: order.paid_grosze,
    paidLabel: formatPriceGroszePl(order.paid_grosze),
    ean13,
    hasValidEan13: ean13 !== null && isValidEan13(ean13),
    pickupCode,
    pickupCodeDisplay: formatPickupCodeDisplay(pickupCode),
    canClose: Boolean(order.can_close),
    createdAtLabel: formatDateTimePl(order.created_at),
    pickupDueAtLabel: order.pickup_due_at ? formatDateTimePl(order.pickup_due_at) : null,
  };
}

export type OrderItemView = {
  id: number;
  area: string;
  legacyId: string;
  name: string;
  variant: string | null;
  qty: number;
  qtyConfirmed: number | null;
  priceLabel: string;
  lineTotalLabel: string;
};

export type OrderEventView = {
  toState: string;
  toStateLabel: string;
  occurredAtLabel: string;
};

export type OrderDetailView = OrderSummaryView & {
  requiresPickupCode: boolean;
  rejectionLabel: string | null;
  adjustmentReason: string | null;
  note: string | null;
  shippingCarrier: string | null;
  trackingNumber: string | null;
  sellerName: string;
  sellerNip: string;
  sellerAddress: string;
  sellerEmail: string;
  sellerPhone: string;
  sellerReturnPolicy: string | null;
  locationAddress: string | null;
  locationOpeningHours: string | null;
  deliveryAddressFormatted: string | null;
  shippingAddressFormatted: string | null;
  items: OrderItemView[];
  events: OrderEventView[];
  canAcceptAdjustment: boolean;
  canReorder: boolean;
  canReview: boolean;
  reviewBlockReason: string | null;
  review: OrderReviewItem | null;
};

function mapOrderItemRow(item: OrderItemRow): OrderItemView {
  return {
    id: item.id,
    area: item.area,
    legacyId: item.legacy_id,
    name: displayOrMissing(item.name),
    variant: item.variant && item.variant.trim() !== '' ? item.variant.trim() : null,
    qty: item.qty,
    qtyConfirmed: item.qty_confirmed,
    priceLabel: formatPriceGroszePl(item.price_grosze),
    lineTotalLabel: formatPriceGroszePl(item.line_total_grosze),
  };
}

function mapOrderEventRow(event: OrderEventRow): OrderEventView {
  return {
    toState: event.to_state,
    toStateLabel: displayOrMissing(event.to_state_label),
    occurredAtLabel: formatDateTimePl(event.occurred_at),
  };
}

export function mapOrderDetailView(order: OrderDetail): OrderDetailView {
  const summary = mapOrderSummaryView({
    ...order,
    ean13: order.pickup?.ean13 ?? order.ean13,
    pickup_code: order.pickup?.pickup_code ?? order.pickup_code,
    pickup_due_at: order.pickup?.pickup_due_at ?? order.pickup_due_at,
  });

  return {
    ...summary,
    requiresPickupCode: Boolean(order.pickup?.requires_pickup_code),
    rejectionLabel:
      typeof order.rejection_label === 'string' && order.rejection_label.trim() !== ''
        ? order.rejection_label.trim()
        : null,
    adjustmentReason:
      typeof order.adjustment_reason === 'string' && order.adjustment_reason.trim() !== ''
        ? order.adjustment_reason.trim()
        : null,
    note: typeof order.note === 'string' && order.note.trim() !== '' ? order.note.trim() : null,
    shippingCarrier:
      typeof order.shipping_carrier === 'string' && order.shipping_carrier.trim() !== ''
        ? order.shipping_carrier.trim()
        : null,
    trackingNumber:
      typeof order.tracking_number === 'string' && order.tracking_number.trim() !== ''
        ? order.tracking_number.trim()
        : null,
    sellerName: displayOrMissing(order.seller?.name),
    sellerNip: displayOrMissing(order.seller?.nip),
    sellerAddress: displayOrMissing(order.seller?.address),
    sellerEmail: displayOrMissing(order.seller?.contact_email),
    sellerPhone: displayOrMissing(order.seller?.contact_phone),
    sellerReturnPolicy:
      typeof order.seller?.return_policy === 'string' && order.seller.return_policy.trim() !== ''
        ? order.seller.return_policy.trim()
        : null,
    locationAddress: order.location
      ? [order.location.address, order.location.city].filter(Boolean).join(', ')
      : null,
    locationOpeningHours:
      order.location?.opening_hours && order.location.opening_hours.trim() !== ''
        ? order.location.opening_hours.trim()
        : null,
    deliveryAddressFormatted: order.delivery_address?.formatted ?? null,
    shippingAddressFormatted: order.shipping_address?.formatted ?? null,
    items: Array.isArray(order.items) ? order.items.map(mapOrderItemRow) : [],
    events: Array.isArray(order.events) ? order.events.map(mapOrderEventRow) : [],
    canAcceptAdjustment: Boolean(order.can_accept_adjustment),
    canReorder: Boolean(order.can_reorder),
    canReview: Boolean(order.can_review),
    reviewBlockReason:
      typeof order.review_block_reason === 'string' && order.review_block_reason.trim() !== ''
        ? order.review_block_reason.trim()
        : null,
    review: order.review ?? null,
  };
}

export type PlanSummaryView = {
  id: number;
  name: string;
  typeLabel: string;
  volumeLabel: string;
  sizeBandLabel: string;
  stateLabel: string;
  isConverted: boolean;
  convertedTankId: number | null;
  itemsCount: number;
  updatedAtLabel: string;
};

export function mapPlanSummaryView(plan: PlanSummary): PlanSummaryView {
  const isConverted = plan.state === 'converted';
  return {
    id: plan.id,
    name: displayOrMissing(plan.name),
    typeLabel: displayOrMissing(plan.type),
    volumeLabel: mapVolumeLabel(plan.liters),
    sizeBandLabel: mapSizeBandLabel(plan.size_band, plan.size_band_label),
    stateLabel: isConverted ? 'Zamieniony w zbiornik' : 'Szkic planu',
    isConverted,
    convertedTankId: plan.converted_tank_id,
    itemsCount: typeof plan.items_count === 'number' ? plan.items_count : 0,
    updatedAtLabel: formatDateTimePl(plan.updated_at),
  };
}

export function mapWatchStatusLabel(status?: string | null): string {
  if (status === 'pending') {
    return 'Oczekuje na dostępność';
  }
  if (status === 'notified') {
    return 'Wysłano powiadomienie';
  }
  return 'brak danych';
}

export function formatPrivacyExportError(error: unknown): string {
  if (error instanceof ApiRequestError) {
    if (error.status === 429) {
      if (typeof error.retryAfterSeconds === 'number' && error.retryAfterSeconds > 0) {
        if (error.retryAfterSeconds >= 60) {
          const minutes = Math.ceil(error.retryAfterSeconds / 60);
          return `Limit pobrań danych został wykorzystany. Spróbuj ponownie za ok. ${minutes} min.`;
        }
        return `Limit pobrań danych został wykorzystany. Spróbuj ponownie za ${error.retryAfterSeconds} s.`;
      }
      return error.message || 'Limit pobrań danych został wykorzystany. Spróbuj ponownie później.';
    }
    return error.message;
  }
  return 'Brak połączenia';
}

export function serializePrivacyExportJson(data: PrivacyExportData): string {
  return JSON.stringify(data, null, 2);
}
