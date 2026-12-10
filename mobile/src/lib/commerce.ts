import {
  ApiRequestError,
  type CartData,
  type CartLineItem,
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
  const normalizedShippingAddresses = Object.entries(payload.shipping_addresses ?? {})
    .sort(([a], [b]) => a.localeCompare(b));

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
