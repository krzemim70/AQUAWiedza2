import {
  ApiRequestError,
  createApiClient,
  type CartData,
  type OrderDetail,
  type OrderSummary,
  type PlanSummary,
  type ResponseLike,
  type SubmitCartPayload,
  type SubmitCartResponse,
} from '@/lib/api';
import {
  createCartSubmitSession,
  extractChangedPriceLines,
  formatGroupDeliveryFromLabel,
  formatPickupCodeDisplay,
  formatPrivacyExportError,
  mapOrderDetailView,
  mapOrderSummaryView,
  mapPlanSummaryView,
  mapWatchStatusLabel,
} from '@/lib/commerce';
import { encodeEan13Barcode, formatEan13Digits } from '@/lib/ean13';
import { isValidEan13 } from '@/lib/supplies';

function makeHttpResponse(
  status: number,
  body: unknown,
  headersMap: Record<string, string> = {}
): ResponseLike {
  const normalized: Record<string, string> = {};
  for (const [key, value] of Object.entries(headersMap)) {
    normalized[key.toLowerCase()] = value;
  }

  return {
    ok: status >= 200 && status < 300,
    status,
    headers: {
      get: (name: string) => normalized[name.toLowerCase()] ?? null,
    },
    async text() {
      return JSON.stringify(body);
    },
  };
}

function makeSampleCart(overrides: Partial<CartData> = {}): CartData {
  return {
    items_count: 2,
    total_grosze: 3000,
    blocked: false,
    price_changed: false,
    price_change_message: null,
    needs_living_notice: true,
    withdrawal_notice: {
      version: '1',
      text: 'Brak prawa odstąpienia dla żywych zwierząt.',
      areas: ['fauna'],
    },
    groups: [
      {
        shop_id: 5,
        shop_name: 'Sklep Akwarystyczny',
        location_id: 11,
        location_name: 'Punkt Centrum',
        location_address: 'ul. Wodna 10',
        location_city: 'Poznań',
        seller: {
          shop_id: 5,
          name: 'Sklep Akwarystyczny Sp. z o.o.',
          slug: 'sklep-akwarystyczny',
          nip: '5260250274',
          address: 'ul. Wodna 10, 61-001 Poznań',
          contact_email: 'kontakt@sklep.pl',
          contact_phone: '+48 500 100 200',
          return_policy: '14 dni dla produktów nieżywych',
          is_business: true,
        },
        mode: 'to_confirm',
        in_stock: false,
        mixed: false,
        can_online: true,
        can_at_pickup: true,
        default_payment_mode: 'at_pickup',
        items_subtotal_grosze: 3000,
        delivery: {
          offers_delivery: true,
          radius_km: 15,
          fee_grosze: 1900,
          free_from_grosze: 10000,
          effective_fee_grosze: 1900,
        },
        shipping: {
          offers_shipping: false,
          location_has_shipping: false,
          all_shippable: false,
          non_shippable_items: ['Neon Innesa'],
          options: [],
        },
        free_delivery_threshold: {
          offers_delivery: true,
          subtotal_grosze: 3000,
          free_from_grosze: 10000,
          missing_grosze: 7000,
          free_reached: false,
          progress_percent: 30,
          threshold_source: 'delivery',
          threshold_label: 'Darmowy dowóz od 100,00 zł',
        },
        upsell: {
          enabled: false,
          suggestions: [],
        },
        items: [
          {
            offer_id: 77,
            shop_id: 5,
            shop_name: 'Sklep Akwarystyczny',
            location_id: 11,
            location_name: 'Punkt Centrum',
            location_address: 'ul. Wodna 10',
            area: 'fauna',
            legacy_id: 'FN0001',
            name: 'Neon Innesa',
            variant: '2 cm',
            qty: 2,
            price_grosze: 1500,
            price_seen_grosze: 1500,
            price_changed: false,
            regular_price_grosze: null,
            line_total_grosze: 3000,
            free_qty: 10,
            in_stock: false,
            shippable: false,
            issue: null,
          },
        ],
      },
    ],
    ...overrides,
  };
}

function makeSampleOrderSummary(overrides: Partial<OrderSummary> = {}): OrderSummary {
  return {
    id: 101,
    public_id: 'ZAM-2026-0101',
    shop_id: 5,
    shop_name: 'Sklep Zamówienia',
    location_id: 11,
    location_name: 'Punkt Centrum',
    location_city: 'Poznań',
    state: 'ready',
    state_label: 'Gotowe do odbioru',
    payment_mode: 'online',
    payment_mode_label: 'Płatność online',
    fulfilment_mode: 'in_stock',
    fulfilment_mode_label: 'Na stanie',
    fulfilment_method: 'pickup',
    fulfilment_method_label: 'Odbiór osobisty',
    total_grosze: 6300,
    delivery_fee_grosze: 0,
    shipping_fee_grosze: 0,
    paid_grosze: 6300,
    refunded_grosze: 0,
    ean13: '5901234123457',
    pickup_code: '482913',
    can_close: false,
    created_at: '2026-12-10T10:15:00Z',
    decided_at: '2026-12-10T10:20:00Z',
    pickup_due_at: '2026-12-12T18:00:00Z',
    finished_at: null,
    ...overrides,
  };
}

function makeSampleOrderDetail(overrides: Partial<OrderDetail> = {}): OrderDetail {
  const summary = makeSampleOrderSummary();
  return {
    ...summary,
    note: null,
    rejection_code: null,
    rejection_label: null,
    adjustment_reason: null,
    decision_due_at: null,
    customer_due_at: null,
    payment_due_at: null,
    shipping_method_name: null,
    shipping_carrier: null,
    tracking_number: null,
    shipped_at: null,
    pickup: {
      ean13: '5901234123457',
      pickup_code: '482913',
      pickup_due_at: '2026-12-12T18:00:00Z',
      requires_pickup_code: true,
    },
    seller: {
      name: 'Sklep Zamówienia Sp. z o.o.',
      nip: '5260250274',
      address: 'ul. Wodna 10, Poznań',
      contact_email: 'kontakt@sklep.pl',
      contact_phone: '+48 500 100 200',
      return_policy: '14 dni dla produktów nieżywych',
    },
    location: {
      id: 11,
      name: 'Punkt Centrum',
      address: 'ul. Wodna 10',
      city: 'Poznań',
      opening_hours: 'Pn-Pt 9:00-18:00',
    },
    delivery_address: null,
    shipping_address: null,
    invoice: null,
    items: [
      {
        id: 1,
        offer_id: 77,
        area: 'fauna',
        legacy_id: 'FN0001',
        name: 'Neon Innesa',
        variant: '2 cm',
        price_grosze: 2100,
        regular_price_grosze: null,
        qty: 3,
        qty_confirmed: 3,
        refunded_qty: 0,
        line_total_grosze: 6300,
      },
    ],
    events: [
      {
        from_state: null,
        to_state: 'new',
        to_state_label: 'Czeka na decyzję sklepu',
        occurred_at: '2026-12-10T10:15:00Z',
      },
      {
        from_state: 'new',
        to_state: 'ready',
        to_state_label: 'Gotowe do odbioru',
        occurred_at: '2026-12-10T11:00:00Z',
      },
    ],
    can_accept_adjustment: false,
    can_reorder: false,
    can_review: false,
    review_block_reason: 'Opinię można wystawić dopiero po odebraniu zamówienia.',
    review: null,
    ...overrides,
  };
}

describe('idempotencja wysyłki koszyka', () => {
  it('ponawia wysyłkę koszyka z tym samym Idempotency-Key po błędzie sieci i czyści klucz po potwierdzeniu', async () => {
    let seq = 0;
    const session = createCartSubmitSession({
      generateId: () => {
        seq += 1;
        return `mob-cart-key-000${seq}`;
      },
    });

    const cart = makeSampleCart();
    const payload: SubmitCartPayload = {
      phone: '+48 500 600 700',
      living_notice: true,
      payment_modes: { '5': 'at_pickup' },
    };

    const usedKeys: string[] = [];
    const networkFailingSender = jest.fn(async (_body: SubmitCartPayload, key: string) => {
      usedKeys.push(key);
      throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
    });

    await expect(session.submit(cart, payload, networkFailingSender)).rejects.toMatchObject({
      status: 0,
      code: 'network_error',
    });

    // Klucz zostaje zachowany do ponowienia.
    expect(session.getPendingKey()).toBe('mob-cart-key-0001');

    const successResponse: SubmitCartResponse = {
      idempotent_replay: false,
      orders: [makeSampleOrderSummary({ id: 200, state: 'new', pickup_code: null, ean13: null })],
      payment: null,
    };

    const okSender = jest.fn(async (_body: SubmitCartPayload, key: string) => {
      usedKeys.push(key);
      return successResponse;
    });

    const result = await session.submit(cart, payload, okSender);

    expect(result.key).toBe('mob-cart-key-0001');
    expect(result.response.orders[0]?.id).toBe(200);
    expect(usedKeys).toEqual(['mob-cart-key-0001', 'mob-cart-key-0001']);
    // Po potwierdzeniu z API klucz zostaje wyczyszczony.
    expect(session.getPendingKey()).toBeNull();

    // Kolejna, nowa wysyłka otrzymuje świeży klucz.
    const nextResult = await session.submit(cart, payload, okSender);
    expect(nextResult.key).toBe('mob-cart-key-0002');
  });

  it('generuje nowy klucz, gdy zmieni się zawartość koszyka lub telefon, i czyści klucz po 422', async () => {
    let seq = 0;
    const session = createCartSubmitSession({
      generateId: () => {
        seq += 1;
        return `mob-cart-key-100${seq}`;
      },
    });

    const cart = makeSampleCart();
    const firstPayload: SubmitCartPayload = {
      phone: '+48 500 600 700',
      living_notice: true,
    };

    await expect(
      session.submit(cart, firstPayload, async () => {
        throw new ApiRequestError(503, 'server_error', 'Serwer chwilowo niedostępny');
      })
    ).rejects.toMatchObject({ status: 503 });
    expect(session.getPendingKey()).toBe('mob-cart-key-1001');

    // Zmiana telefonu wymusza nowy klucz (zgodnie z kontrolą cart_hash w backendzie).
    const changedPayload: SubmitCartPayload = {
      phone: '+48 500 600 999',
      living_notice: true,
    };
    const seenKeys: string[] = [];
    await expect(
      session.submit(cart, changedPayload, async (_body, key) => {
        seenKeys.push(key);
        throw new ApiRequestError(422, 'validation_failed', 'Błąd walidacji');
      })
    ).rejects.toMatchObject({ status: 422 });

    expect(seenKeys).toEqual(['mob-cart-key-1002']);
    expect(session.getPendingKey()).toBeNull();
  });

  it('klient API przesyła nagłówek Idempotency-Key dla POST /api/v1/cart/submit', async () => {
    const fetchMock = jest.fn(async () =>
      makeHttpResponse(201, {
        data: {
          idempotent_replay: false,
          orders: [makeSampleOrderSummary({ id: 55 })],
          payment: null,
        },
      })
    );
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
    });

    const res = await client.submitCart(
      { phone: '+48 500 600 700', living_notice: true },
      'mob-cart-submit-0001'
    );

    expect(res.orders[0]?.id).toBe(55);
    expect(fetchMock).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/cart/submit',
      expect.objectContaining({
        method: 'POST',
        headers: expect.objectContaining({
          'Idempotency-Key': 'mob-cart-submit-0001',
        }),
      })
    );
  });
});

describe('mapowanie zamówienia i kodu odbioru', () => {
  it('mapuje gotowe zamówienie z kodem odbioru, poprawnym EAN-13, sprzedawcą i blokadą opinii przed odbiorem', () => {
    const detail = makeSampleOrderDetail();
    const view = mapOrderDetailView(detail);

    expect(view.id).toBe(101);
    expect(view.publicId).toBe('ZAM-2026-0101');
    expect(view.shopName).toBe('Sklep Zamówienia');
    expect(view.stateTone).toBe('success');
    expect(view.totalLabel).toBe('63,00\u00A0zł');
    expect(view.paidLabel).toBe('63,00\u00A0zł');
    expect(view.ean13).toBe('5901234123457');
    expect(view.hasValidEan13).toBe(true);
    expect(view.pickupCode).toBe('482913');
    expect(view.pickupCodeDisplay).toBe('482 913');
    expect(view.requiresPickupCode).toBe(true);
    expect(view.canClose).toBe(false);
    expect(view.canReview).toBe(false);
    expect(view.reviewBlockReason).toBe('Opinię można wystawić dopiero po odebraniu zamówienia.');
    expect(view.sellerNip).toBe('5260250274');
    expect(view.items).toHaveLength(1);
    expect(view.items[0]?.lineTotalLabel).toBe('63,00\u00A0zł');
    expect(view.events).toHaveLength(2);
  });

  it('ukrywa kod odbioru i odblokowuje ocenę po odbiorze zamówienia', () => {
    const pickedUp = makeSampleOrderDetail({
      state: 'picked_up',
      state_label: 'Odebrane',
      pickup_code: null,
      pickup: {
        ean13: '5901234123457',
        pickup_code: null,
        pickup_due_at: null,
        requires_pickup_code: true,
      },
      can_reorder: true,
      can_review: true,
      review_block_reason: null,
    });

    const view = mapOrderDetailView(pickedUp);

    expect(view.pickupCode).toBeNull();
    expect(view.pickupCodeDisplay).toBeNull();
    expect(view.canReview).toBe(true);
    expect(view.canReorder).toBe(true);
    expect(formatPickupCodeDisplay('123456')).toBe('123 456');
    expect(formatPickupCodeDisplay('')).toBeNull();
    expect(formatPickupCodeDisplay(null)).toBeNull();
  });

  it('zwraca „brak danych” dla brakujących pól zamówienia i wykrywa niepoprawny EAN-13', () => {
    const view = mapOrderSummaryView(
      makeSampleOrderSummary({
        shop_name: '',
        location_name: null,
        location_city: null,
        ean13: '5901234123458', // błędna cyfra kontrolna
        pickup_code: null,
      })
    );

    expect(view.shopName).toBe('brak danych');
    expect(view.locationLabel).toBe('brak danych');
    expect(view.hasValidEan13).toBe(false);
    expect(view.pickupCodeDisplay).toBeNull();
  });
});

describe('walidacja i kodowanie EAN-13 kodu kreskowego', () => {
  it('waliduje kod przez isValidEan13 z lib/supplies.ts i buduje 95 modułów EAN-13', () => {
    expect(isValidEan13('5901234123457')).toBe(true);
    expect(isValidEan13('4004218294561')).toBe(true);

    const encoded = encodeEan13Barcode('5901234123457');
    expect(encoded).not.toBeNull();
    expect(encoded?.code).toBe('5901234123457');
    expect(encoded?.formattedDigits).toBe('5 901234 123457');
    expect(encoded?.modules).toHaveLength(95);
    expect(encoded?.modules).toMatch(/^[01]{95}$/);
    // Lewy, środkowy i prawy znacznik EAN-13.
    expect(encoded?.modules.slice(0, 3)).toBe('101');
    expect(encoded?.modules.slice(45, 50)).toBe('01010');
    expect(encoded?.modules.slice(92, 95)).toBe('101');

    const encodedSecond = encodeEan13Barcode(' 4004218294561 ');
    expect(encodedSecond?.modules).toHaveLength(95);
    expect(formatEan13Digits('4004218294561')).toBe('4 004218 294561');
  });

  it('odrzuca niepoprawny kod EAN-13 i nie generuje pasków', () => {
    expect(isValidEan13('5901234123458')).toBe(false);
    expect(encodeEan13Barcode('5901234123458')).toBeNull();
    expect(encodeEan13Barcode('400421829456')).toBeNull();
    expect(encodeEan13Barcode('abcdefghijklm')).toBeNull();
    expect(encodeEan13Barcode('')).toBeNull();
    expect(encodeEan13Barcode(null)).toBeNull();
  });
});

describe('pomocnicze mapowania koszyka, planów, obserwacji i eksportu danych', () => {
  it('wyodrębnia zmienione ceny, etykiety dostawy, planów, obserwacji i limitu eksportu', () => {
    const cart = makeSampleCart({
      price_changed: true,
      groups: [
        {
          ...makeSampleCart().groups[0]!,
          items: [
            {
              ...makeSampleCart().groups[0]!.items[0]!,
              price_grosze: 2100,
              price_seen_grosze: 1500,
              price_changed: true,
            },
          ],
        },
      ],
    });

    expect(extractChangedPriceLines(cart)).toHaveLength(1);
    expect(formatGroupDeliveryFromLabel(cart.groups[0]!)).toBe('Dostawa od 19,00\u00A0zł');

    const plan: PlanSummary = {
      id: 7,
      name: 'Roślinne 112 l',
      type: 'Roślinne',
      size_band: 'medium',
      size_band_label: 'Średnie (101-250 l)',
      liters: 112,
      temp_band: null,
      ph_band: null,
      state: 'draft',
      converted_tank_id: null,
      items_count: 3,
      created_at: '2026-12-10T08:00:00Z',
      updated_at: '2026-12-10T09:00:00Z',
    };
    const planView = mapPlanSummaryView(plan);
    expect(planView.volumeLabel).toBe('112 l');
    expect(planView.stateLabel).toBe('Szkic planu');
    expect(planView.itemsCount).toBe(3);

    expect(mapWatchStatusLabel('pending')).toBe('Oczekuje na dostępność');
    expect(mapWatchStatusLabel('notified')).toBe('Wysłano powiadomienie');
    expect(mapWatchStatusLabel(null)).toBe('brak danych');

    const rateLimitMinutes = new ApiRequestError(429, 'rate_limit_exceeded', 'Limit', {
      retryAfterSeconds: 1800,
    });
    expect(formatPrivacyExportError(rateLimitMinutes)).toContain('30 min');

    const rateLimitSeconds = new ApiRequestError(429, 'rate_limit_exceeded', 'Limit', {
      retryAfterSeconds: 45,
    });
    expect(formatPrivacyExportError(rateLimitSeconds)).toContain('45 s');
  });
});
