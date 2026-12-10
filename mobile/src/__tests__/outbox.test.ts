import {
  ApiRequestError,
  createApiClient,
  type CreateMeasurementPayload,
  type ResponseLike,
  type SaveMeasurementResponse,
} from '@/lib/api';
import {
  classifyOutboxError,
  createOutboxQueue,
  generateUuidV4,
  MemoryOutboxStore,
} from '@/lib/outbox';

function makeSavedResponse(payload: CreateMeasurementPayload, tankId: number): SaveMeasurementResponse {
  return {
    measurement: {
      id: 101,
      tank_id: tankId,
      measured_at: payload.measured_at,
      source: 'manual',
      method: payload.method ?? null,
      calibration_status: null,
      device_sensor_id: null,
      idempotency_key: payload.idempotency_key,
      values: payload.values,
      warnings: [],
    },
    water_hints: null,
  };
}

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

describe('kolejka offline pomiarów (offline_outbox)', () => {
  it('generuje poprawny klucz UUID v4', () => {
    const id = generateUuidV4();
    expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  });

  it('zapisuje pomiar w kolejce i usuwa go po udanym wysłaniu', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({
      store,
      generateId: () => '11111111-1111-4111-8111-111111111111',
      now: () => new Date('2026-12-09T10:00:00Z'),
    });
    await queue.setUser(1);

    const item = await queue.enqueueMeasurement(12, {
      measuredAt: '2026-12-09T09:55:00Z',
      method: 'drop',
      values: { ph: 7.2, temp_c: 24.5 },
    });

    expect(item.idempotencyKey).toBe('11111111-1111-4111-8111-111111111111');
    expect(await queue.getPendingCount(12)).toBe(1);

    const sender = jest.fn(async (tankId: number, payload: CreateMeasurementPayload) =>
      makeSavedResponse(payload, tankId)
    );

    const result = await queue.flush(sender);

    expect(result).toEqual({
      sent: 1,
      retried: 0,
      rejected: 0,
      stoppedEarly: false,
    });
    expect(sender).toHaveBeenCalledTimes(1);
    expect(sender).toHaveBeenCalledWith(12, {
      idempotency_key: '11111111-1111-4111-8111-111111111111',
      measured_at: '2026-12-09T09:55:00Z',
      method: 'drop',
      values: { ph: 7.2, temp_c: 24.5 },
    });
    expect(await queue.getPendingCount(12)).toBe(0);
    expect(await queue.getItemsForTank(12)).toEqual([]);
  });

  it('zostawia wpis po błędzie sieci i wysyła dokładnie ten sam idempotency_key przy ponowieniu', async () => {
    const store = new MemoryOutboxStore();
    let seq = 0;
    const queue = createOutboxQueue({
      store,
      generateId: () => {
        seq += 1;
        return `22222222-2222-4222-8222-22222222222${seq}`;
      },
      now: () => new Date('2026-12-09T10:05:00Z'),
    });
    await queue.setUser(1);

    await queue.enqueueMeasurement(5, {
      measuredAt: '2026-12-09T10:00:00Z',
      method: 'strip',
      values: { no3: 20 },
    });

    const sentKeys: string[] = [];
    const offlineSender = jest.fn(async (_tankId: number, payload: CreateMeasurementPayload) => {
      sentKeys.push(payload.idempotency_key);
      throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
    });

    const firstAttempt = await queue.flush(offlineSender);
    expect(firstAttempt.sent).toBe(0);
    expect(firstAttempt.retried).toBe(1);
    expect(firstAttempt.stoppedEarly).toBe(true);
    expect(await queue.getPendingCount(5)).toBe(1);

    const pendingItems = await queue.getItemsForTank(5);
    expect(pendingItems).toHaveLength(1);
    expect(pendingItems[0]?.status).toBe('pending');
    expect(pendingItems[0]?.attempts).toBe(1);
    expect(pendingItems[0]?.lastError).toBe('Brak połączenia');

    const onlineSender = jest.fn(async (tankId: number, payload: CreateMeasurementPayload) => {
      sentKeys.push(payload.idempotency_key);
      return makeSavedResponse(payload, tankId);
    });

    const secondAttempt = await queue.flush(onlineSender);
    expect(secondAttempt.sent).toBe(1);
    expect(secondAttempt.retried).toBe(0);
    expect(await queue.getPendingCount(5)).toBe(0);
    expect(sentKeys).toEqual([
      '22222222-2222-4222-8222-222222222221',
      '22222222-2222-4222-8222-222222222221',
    ]);
  });

  it('oznacza wpis jako odrzucony po błędzie 422 z komunikatem i nie ponawia go', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({
      store,
      generateId: () => '33333333-3333-4333-8333-333333333333',
      now: () => new Date('2026-12-09T11:00:00Z'),
    });
    await queue.setUser(1);

    await queue.enqueueMeasurement(7, {
      measuredAt: '2026-12-09T10:50:00Z',
      values: { ph: 7.4 },
    });

    const rejectingSender = jest.fn(async () => {
      throw new ApiRequestError(422, 'validation_failed', 'Podane dane są nieprawidłowe.', {
        fieldErrors: {
          ph: ['Pole pH ma nieprawidłową wartość.'],
        },
      });
    });

    const first = await queue.flush(rejectingSender);
    expect(first).toEqual({
      sent: 0,
      retried: 0,
      rejected: 1,
      stoppedEarly: false,
    });
    expect(await queue.getPendingCount(7)).toBe(0);

    const items = await queue.getItemsForTank(7);
    expect(items).toHaveLength(1);
    expect(items[0]?.status).toBe('rejected');
    expect(items[0]?.lastError).toBe('Pole pH ma nieprawidłową wartość.');

    // Kolejne flush nie wysyła już odrzuconego wpisu.
    const nextSender = jest.fn(async (tankId: number, payload: CreateMeasurementPayload) =>
      makeSavedResponse(payload, tankId)
    );
    const second = await queue.flush(nextSender);
    expect(second.sent).toBe(0);
    expect(nextSender).not.toHaveBeenCalled();
  });

  it('poprawnie klasyfikuje kody błędów HTTP dla kolejki offline', () => {
    expect(classifyOutboxError(new ApiRequestError(0, 'network_error', 'Brak połączenia'))).toBe(
      'retry'
    );
    expect(classifyOutboxError(new ApiRequestError(500, 'server_error', 'Błąd serwera'))).toBe(
      'retry'
    );
    expect(classifyOutboxError(new ApiRequestError(503, 'unavailable', 'Niedostępny'))).toBe(
      'retry'
    );
    expect(classifyOutboxError(new ApiRequestError(401, 'unauthenticated', 'Sesja wygasła'))).toBe(
      'retry'
    );
    expect(classifyOutboxError(new ApiRequestError(408, 'timeout', 'Przekroczono czas'))).toBe(
      'retry'
    );
    expect(classifyOutboxError(new ApiRequestError(429, 'rate_limit', 'Zbyt wiele prób'))).toBe(
      'retry'
    );
    expect(classifyOutboxError(new ApiRequestError(422, 'validation_failed', 'Błąd danych'))).toBe(
      'reject'
    );
    expect(classifyOutboxError(new ApiRequestError(400, 'bad_request', 'Złe żądanie'))).toBe(
      'reject'
    );
    expect(classifyOutboxError(new ApiRequestError(404, 'resource_not_found', 'Brak'))).toBe(
      'reject'
    );
  });

  it('wywołuje onRequestSuccess po udanym żądaniu API i wysyła nagłówek Idempotency-Key', async () => {
    const onRequestSuccess = jest.fn();
    const fetchMock = jest.fn(async () =>
      makeHttpResponse(201, {
        data: {
          measurement: {
            id: 1,
            tank_id: 3,
            measured_at: '2026-12-09T10:00:00Z',
            source: 'manual',
            method: 'drop',
            calibration_status: null,
            device_sensor_id: null,
            idempotency_key: 'abc-123',
            values: { ph: 7.0 },
            warnings: [],
          },
          water_hints: null,
        },
      })
    );

    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
      onRequestSuccess,
    });

    await client.saveMeasurement(
      3,
      {
        idempotency_key: 'abc-123',
        measured_at: '2026-12-09T10:00:00Z',
        method: 'drop',
        values: { ph: 7.0 },
      },
      { skipSuccessHandler: true }
    );

    expect(fetchMock).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/tanks/3/measurements',
      expect.objectContaining({
        method: 'POST',
        headers: expect.objectContaining({
          'Idempotency-Key': 'abc-123',
        }),
      })
    );
    expect(onRequestSuccess).not.toHaveBeenCalled();

    const getTanksMock = jest.fn(async () =>
      makeHttpResponse(200, {
        data: [],
        meta: { tank_count: 0, tank_limit: 1, can_add: true },
      })
    );
    const clientForGet = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: getTanksMock,
      onRequestSuccess,
    });

    const tanksResult = await clientForGet.getTanks();
    expect(tanksResult.meta).toEqual({ tank_count: 0, tank_limit: 1, can_add: true });
    expect(onRequestSuccess).toHaveBeenCalledTimes(1);
  });

  it('nie wysyła wpisów użytkownika A po zalogowaniu użytkownika B', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({ store });
    await queue.setUser(1);
    await queue.enqueueMeasurement(3, { measuredAt: '2026-12-09T10:00:00Z', values: { ph: 7 } });

    await queue.setUser(2);
    const sender = jest.fn();
    const result = await queue.flush(sender);

    expect(sender).not.toHaveBeenCalled();
    expect(result.sent).toBe(0);
    expect(await store.listAll()).toHaveLength(0);
  });
});

