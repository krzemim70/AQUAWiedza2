import {
  ApiRequestError,
  createApiClient,
  type CreateSupplyEventPayload,
  type RecordSupplyEventResponse,
  type ResponseLike,
  type SupplyItem,
} from '@/lib/api';
import { createOutboxQueue, MemoryOutboxStore } from '@/lib/outbox';
import {
  computeGs1CheckDigit,
  formatDateOnlyPl,
  formatDaysRemainingPl,
  formatDosageSummary,
  formatPackageVariantLabel,
  formatPriceGroszePl,
  isValidDateOnlyIso,
  isValidEan13,
  isValidUpcA,
  mapSupplyView,
  validateBarcode,
} from '@/lib/supplies';

function makeHttpResponse(status: number, body: unknown): ResponseLike {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: {
      get: () => null,
    },
    async text() {
      return JSON.stringify(body);
    },
  };
}

function makeVerifiedSupply(overrides: Partial<SupplyItem> = {}): SupplyItem {
  return {
    id: 41,
    tank_id: 10,
    tank_name: 'Roślinne 100',
    tank_volume_liters: 100,
    catalog_id: 'CH0048',
    name: 'Seachem Prime',
    unit: 'ml',
    unit_label: 'ml',
    package_amount: 250,
    remaining_amount: 250,
    opened_at: '2026-12-01T08:00:00Z',
    balance_at: '2026-12-01T08:00:00Z',
    interval_days: 7,
    manual_reminder_on: null,
    preferred_shop_id: null,
    dosage: {
      verified: true,
      dose_amount: 5,
      unit: 'ml',
      dose_per_liters: 200,
      interval_days: 7,
      evidence: {
        source_kind: 'manufacturer_label',
        source_label: 'Etykieta producenta',
        source_ref: 'Seachem Prime: karta produktu',
        quote: 'Dawkowanie: 5 ml na 200 l wody raz w tygodniu.',
        record_id: 'CH0048',
        batch: 3,
        verified_at: '2026-12-01T07:00:00Z',
        text: 'Etykieta producenta: Dawkowanie: 5 ml na 200 l wody raz w tygodniu.',
      },
    },
    forecast: {
      has_forecast: true,
      has_schedule: true,
      remaining_amount: 247.5,
      dose_per_use: 2.5,
      days_remaining: 693,
      missing_data_reason: null,
      needs_tank_volume: false,
      low_stock: false,
    },
    reorder_offers: [
      {
        offer_id: 502,
        shop_id: 9,
        shop_name: 'Sklep Tania Wysyłka',
        shop_slug: 'sklep-tania-wysylka',
        location_city: 'Poznań',
        variant: '250 ml',
        ean: '4004218294561',
        price_grosze: 4200,
        delivery_fee_grosze: 999,
        total_grosze: 5199,
        delivery_label: 'Dostawa od 9,99\u00A0zł',
        in_stock: true,
        offer_url: '/oferta/502-seachem-prime',
      },
    ],
    archived_at: null,
    ...overrides,
  };
}

function makeEventResponse(
  supplyId: number,
  payload: CreateSupplyEventPayload
): RecordSupplyEventResponse {
  return {
    event: {
      id: 700,
      supply_id: supplyId,
      kind: payload.kind,
      occurred_at: payload.occurred_at,
      delta_amount: payload.kind === 'use' ? -2.5 : 250,
      source: payload.source ?? 'manual',
      device_sensor_id: null,
      idempotency_key: payload.idempotency_key,
    },
    supply: makeVerifiedSupply({ id: supplyId }),
  };
}

describe('walidacja kodów kreskowych EAN-13 i UPC-A', () => {
  it('akceptuje poprawne kody EAN-13 (13 cyfr) i UPC-A (12 cyfr)', () => {
    expect(computeGs1CheckDigit('400421829456')).toBe(1);
    expect(computeGs1CheckDigit('00011604330')).toBe(4);
    expect(computeGs1CheckDigit('590123412345')).toBe(7);

    expect(isValidEan13('4004218294561')).toBe(true);
    expect(isValidEan13('0000116043304')).toBe(true);
    expect(isValidEan13('5901234123457')).toBe(true);
    expect(isValidUpcA('000116043304')).toBe(true);

    expect(validateBarcode('4004218294561')).toEqual({
      ok: true,
      code: '4004218294561',
      format: 'EAN-13',
    });
    expect(validateBarcode(' 0001 1604 3304 ')).toEqual({
      ok: true,
      code: '000116043304',
      format: 'UPC-A',
    });
  });

  it('odrzuca błędną cyfrę kontrolną, niewłaściwą długość i znaki niebędące cyframi', () => {
    expect(isValidEan13('5901234123458')).toBe(false);
    expect(isValidUpcA('000116043305')).toBe(false);

    expect(validateBarcode('5901234123458').ok).toBe(false);
    expect(validateBarcode('000116043305').ok).toBe(false);
    expect(validateBarcode('40042181').ok).toBe(false);
    expect(validateBarcode('12345678901234').ok).toBe(false);
    expect(validateBarcode('400421829456X').ok).toBe(false);
    expect(validateBarcode('   ').ok).toBe(false);
  });
});

describe('mapowanie odpowiedzi zapasu, prognozy i ofert', () => {
  const originalApiUrl = process.env.EXPO_PUBLIC_API_URL;

  beforeEach(() => {
    delete process.env.EXPO_PUBLIC_API_URL;
  });

  afterEach(() => {
    if (originalApiUrl === undefined) {
      delete process.env.EXPO_PUBLIC_API_URL;
    } else {
      process.env.EXPO_PUBLIC_API_URL = originalApiUrl;
    }
  });

  it('mapuje zapas ze zweryfikowaną prognozą, dowodem i ofertą zakupu', () => {
    const view = mapSupplyView(makeVerifiedSupply());

    expect(view.id).toBe(41);
    expect(view.name).toBe('Seachem Prime');
    expect(view.tankName).toBe('Roślinne 100');
    expect(view.remainingAmount).toBe(247.5);
    expect(view.remainingLabel).toBe('247,5 / 250 ml');
    expect(view.progressPercent).toBe(99);
    expect(view.hasForecast).toBe(true);
    expect(view.daysRemaining).toBe(693);
    expect(view.daysRemainingLabel).toBe('693 dni');
    expect(view.dosePerUseLabel).toBe('2,5 ml');
    expect(view.intervalLabel).toBe('co 7 dni');
    expect(view.lowStock).toBe(false);
    expect(view.canRecordUse).toBe(true);
    expect(view.dosageSummary).toBe('5 ml na 200 l, co 7 dni');
    expect(view.dosageEvidence).toHaveLength(1);
    expect(view.dosageEvidence[0]?.record_id).toBe('CH0048');
    expect(view.dosageEvidence[0]?.source).toBe(
      'Etykieta producenta (Seachem Prime: karta produktu)'
    );

    expect(view.reorderOffers).toEqual([
      {
        offerId: 502,
        shopName: 'Sklep Tania Wysyłka',
        locationCity: 'Poznań',
        variant: '250 ml',
        priceLabel: '42,00\u00A0zł',
        deliveryLabel: 'Dostawa od 9,99\u00A0zł',
        totalLabel: '51,99\u00A0zł',
        offerUrl: 'http://localhost:8000/oferta/502-seachem-prime',
      },
    ]);
  });

  it('mapuje brak litrażu zbiornika na jawny komunikat bez zgadywania prognozy', () => {
    const supply = makeVerifiedSupply({
      tank_volume_liters: null,
      forecast: {
        has_forecast: false,
        has_schedule: true,
        remaining_amount: 250,
        dose_per_use: null,
        days_remaining: null,
        missing_data_reason: 'brak danych: uzupełnij litraż zbiornika',
        needs_tank_volume: true,
        low_stock: false,
      },
    });

    const view = mapSupplyView(supply);

    expect(view.hasForecast).toBe(false);
    expect(view.daysRemaining).toBeNull();
    expect(view.daysRemainingLabel).toBe('brak danych');
    expect(view.dosePerUseLabel).toBe('brak danych');
    expect(view.needsTankVolume).toBe(true);
    expect(view.missingDataReason).toBe('brak danych: uzupełnij litraż zbiornika');
    expect(view.canRecordUse).toBe(false);
  });

  it('mapuje zapas bez dawkowania producenta z ręcznym terminem przypomnienia', () => {
    const supply = makeVerifiedSupply({
      id: 42,
      catalog_id: 'CH0021',
      name: 'Pokarm płatkowany',
      unit: 'g',
      unit_label: 'g',
      package_amount: 100,
      remaining_amount: 100,
      interval_days: null,
      manual_reminder_on: '2027-01-15',
      dosage: null,
      forecast: {
        has_forecast: false,
        has_schedule: false,
        remaining_amount: 100,
        dose_per_use: null,
        days_remaining: null,
        missing_data_reason: 'brak danych dawkowania producenta w bazie',
        needs_tank_volume: false,
        low_stock: false,
      },
      reorder_offers: [],
    });

    const view = mapSupplyView(supply);

    expect(view.hasForecast).toBe(false);
    expect(view.daysRemainingLabel).toBe('brak danych');
    expect(view.dosageSummary).toBe('brak danych');
    expect(view.dosageEvidence).toEqual([]);
    expect(view.manualReminderOn).toBe('2027-01-15');
    expect(view.manualReminderLabel).toBe('15.01.2027');
    expect(view.missingDataReason).toBe('brak danych dawkowania producenta w bazie');
    expect(view.canRecordUse).toBe(false);
    expect(view.reorderOffers).toEqual([]);
  });

  it('poprawnie formatuje dni, ceny, daty i etykiety opakowań', () => {
    expect(formatDaysRemainingPl(0)).toBe('0 dni');
    expect(formatDaysRemainingPl(1)).toBe('1 dzień');
    expect(formatDaysRemainingPl(2)).toBe('2 dni');
    expect(formatDaysRemainingPl(14)).toBe('14 dni');
    expect(formatDaysRemainingPl(null)).toBe('brak danych');

    expect(formatPriceGroszePl(4200)).toBe('42,00\u00A0zł');
    expect(formatPriceGroszePl(999)).toBe('9,99\u00A0zł');
    expect(formatPriceGroszePl(null)).toBe('brak danych');

    expect(formatDateOnlyPl('2027-02-01')).toBe('01.02.2027');
    expect(formatDateOnlyPl(null)).toBe('brak danych');
    expect(isValidDateOnlyIso('2027-02-28')).toBe(true);
    expect(isValidDateOnlyIso('2027-02-31')).toBe(false);

    expect(formatDosageSummary(null)).toBe('brak danych');
    expect(formatPackageVariantLabel(null)).toBe('brak danych');
    expect(
      formatPackageVariantLabel({
        ean: '4004218294561',
        package_amount: 250,
        unit: 'ml',
        label: '250 ml',
      })
    ).toBe('250 ml');
  });
});

describe('zdarzenia zapasu przez kolejkę offline (offline_outbox)', () => {
  it('zapisuje zdarzenia use i restock w kolejce i usuwa po wysłaniu', async () => {
    const store = new MemoryOutboxStore();
    let seq = 0;
    const queue = createOutboxQueue({
      store,
      generateId: () => {
        seq += 1;
        return `aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa${seq}`;
      },
      now: () => new Date('2026-12-09T10:00:00Z'),
    });
    await queue.setUser(7);

    const useItem = await queue.enqueueSupplyEvent(41, 10, {
      kind: 'use',
      occurredAt: '2026-12-09T09:55:00Z',
      supplyName: 'Seachem Prime',
    });
    const restockItem = await queue.enqueueSupplyEvent(41, 10, {
      kind: 'restock',
      occurredAt: '2026-12-09T10:00:00Z',
      supplyName: 'Seachem Prime',
    });

    expect(useItem.kind).toBe('supply_event');
    expect(useItem.userId).toBe(7);
    expect(useItem.idempotencyKey).toBe('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1');
    expect(restockItem.idempotencyKey).toBe('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2');
    expect(await queue.getPendingSupplyEventCount(41)).toBe(2);
    // Zdarzenia zapasów nie mieszają się z pomiarami zbiornika.
    expect(await queue.getItemsForTank(10)).toEqual([]);

    const sendMeasurement = jest.fn();
    const sendSupplyEvent = jest.fn(
      async (supplyId: number, payload: CreateSupplyEventPayload) =>
        makeEventResponse(supplyId, payload)
    );

    const result = await queue.flush({ sendMeasurement, sendSupplyEvent });

    expect(result).toEqual({
      sent: 2,
      retried: 0,
      rejected: 0,
      stoppedEarly: false,
    });
    expect(sendMeasurement).not.toHaveBeenCalled();
    expect(sendSupplyEvent).toHaveBeenCalledTimes(2);
    expect(sendSupplyEvent).toHaveBeenNthCalledWith(1, 41, {
      kind: 'use',
      idempotency_key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1',
      occurred_at: '2026-12-09T09:55:00Z',
      source: 'manual',
    });
    expect(sendSupplyEvent).toHaveBeenNthCalledWith(2, 41, {
      kind: 'restock',
      idempotency_key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2',
      occurred_at: '2026-12-09T10:00:00Z',
      source: 'manual',
    });
    expect(await queue.getPendingSupplyEventCount()).toBe(0);
  });

  it('ponawia zdarzenie zapasu z tym samym idempotency_key po błędzie sieci', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({
      store,
      generateId: () => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
      now: () => new Date('2026-12-09T11:00:00Z'),
    });
    await queue.setUser(3);

    await queue.enqueueSupplyEvent(41, 10, {
      kind: 'use',
      occurredAt: '2026-12-09T10:59:00Z',
    });

    const sentKeys: string[] = [];
    const offlineSender = jest.fn(async (_supplyId: number, payload: CreateSupplyEventPayload) => {
      sentKeys.push(payload.idempotency_key);
      throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
    });

    const first = await queue.flush({
      sendMeasurement: jest.fn(),
      sendSupplyEvent: offlineSender,
    });
    expect(first.retried).toBe(1);
    expect(first.stoppedEarly).toBe(true);
    expect(await queue.getPendingSupplyEventCount(41)).toBe(1);

    const onlineSender = jest.fn(async (supplyId: number, payload: CreateSupplyEventPayload) => {
      sentKeys.push(payload.idempotency_key);
      return makeEventResponse(supplyId, payload);
    });

    const second = await queue.flush({
      sendMeasurement: jest.fn(),
      sendSupplyEvent: onlineSender,
    });
    expect(second.sent).toBe(1);
    expect(await queue.getPendingSupplyEventCount(41)).toBe(0);
    expect(sentKeys).toEqual([
      'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
      'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
    ]);
  });

  it('oznacza zdarzenie zapasu jako odrzucone po 422 i nie wysyła go ponownie', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({
      store,
      generateId: () => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
      now: () => new Date('2026-12-09T12:00:00Z'),
    });
    await queue.setUser(3);

    await queue.enqueueSupplyEvent(42, 10, { kind: 'use' });

    const rejectingSender = jest.fn(async () => {
      throw new ApiRequestError(422, 'validation_failed', 'Błąd walidacji', {
        fieldErrors: {
          dose_amount: ['brak danych dawkowania producenta w bazie'],
        },
      });
    });

    const first = await queue.flush({
      sendMeasurement: jest.fn(),
      sendSupplyEvent: rejectingSender,
    });
    expect(first).toEqual({
      sent: 0,
      retried: 0,
      rejected: 1,
      stoppedEarly: false,
    });

    const items = await queue.getSupplyEventItems(42);
    expect(items).toHaveLength(1);
    expect(items[0]?.status).toBe('rejected');
    expect(items[0]?.lastError).toBe('brak danych dawkowania producenta w bazie');

    const retrySender = jest.fn();
    await queue.flush({ sendMeasurement: jest.fn(), sendSupplyEvent: retrySender });
    expect(retrySender).not.toHaveBeenCalled();
  });

  it('czyści zakolejkowane zdarzenia zapasu przy zmianie użytkownika', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({ store });
    await queue.setUser(1);
    await queue.enqueueSupplyEvent(41, 10, { kind: 'restock' });

    await queue.setUser(2);
    const sendSupplyEvent = jest.fn();
    const result = await queue.flush({ sendMeasurement: jest.fn(), sendSupplyEvent });

    expect(sendSupplyEvent).not.toHaveBeenCalled();
    expect(result.sent).toBe(0);
    expect(await queue.getSupplyEventItems()).toEqual([]);
  });

  it('klient API wysyła nagłówek Idempotency-Key dla zdarzeń zapasu i tank_id dla skanera', async () => {
    const eventFetch = jest.fn(async () =>
      makeHttpResponse(201, {
        data: makeEventResponse(41, {
          kind: 'use',
          idempotency_key: 'offline-use-001',
          occurred_at: '2026-12-09T10:00:00Z',
          source: 'manual',
        }),
      })
    );
    const onRequestSuccess = jest.fn();
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: eventFetch,
      onRequestSuccess,
    });

    await client.recordSupplyEvent(
      41,
      {
        kind: 'use',
        idempotency_key: 'offline-use-001',
        occurred_at: '2026-12-09T10:00:00Z',
        source: 'manual',
      },
      { skipSuccessHandler: true }
    );

    expect(eventFetch).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/supplies/41/events',
      expect.objectContaining({
        method: 'POST',
        headers: expect.objectContaining({
          'Idempotency-Key': 'offline-use-001',
        }),
      })
    );
    expect(onRequestSuccess).not.toHaveBeenCalled();

    const barcodeFetch = jest.fn(async () =>
      makeHttpResponse(200, {
        data: {
          code: '4004218294561',
          format: 'EAN-13',
          record: {
            area: 'care',
            catalog_id: 'CH0048',
            name: 'Seachem Prime',
            producer: 'Seachem',
            category: 'Uzdatniacz',
            thumbnail_url: null,
          },
          package: {
            ean: '4004218294561',
            package_amount: 250,
            unit: 'ml',
            label: '250 ml',
          },
          packages: [],
          dosage: null,
          dosage_missing_reason: 'brak danych dawkowania producenta w bazie',
          contraindications: [],
          contraindication_warning: null,
          offers: [],
          can_save_supply: true,
        },
      })
    );
    const barcodeClient = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: barcodeFetch,
    });

    const lookup = await barcodeClient.lookupBarcode('4004218294561', { tankId: 10 });
    expect(lookup.record.catalog_id).toBe('CH0048');
    expect(barcodeFetch).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/barcodes/4004218294561?tank_id=10',
      expect.objectContaining({ method: 'GET' })
    );
  });
});
