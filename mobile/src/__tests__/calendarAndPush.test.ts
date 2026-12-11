import {
  ApiRequestError,
  createApiClient,
  type CompleteReminderResponse,
  type JournalEntryItem,
  type JournalListMeta,
  type NotificationPreferencesData,
  type ReminderOccurrenceItem,
  type ReminderSuggestionItem,
  type ResponseLike,
} from '@/lib/api';
import {
  buildMonthCalendarGrid,
  filterOccurrencesForDay,
  formatMonthTitlePl,
  getMonthDateRange,
  mapJournalEntryView,
  mapJournalPaginationView,
  mapReminderOccurrenceView,
  mapReminderSuggestionView,
  mapReminderTypeLabel,
  shiftMonth,
  validateJournalEntryInput,
  validateReminderFormInput,
} from '@/lib/calendar';
import {
  buildNotificationPreferencesPatch,
  isValidTimeHHMM,
  mapNotificationPreferencesView,
  validateDailyLimitInput,
} from '@/lib/notifications';
import { createOutboxQueue, MemoryOutboxStore } from '@/lib/outbox';
import {
  createPushManager,
  isValidExpoPushToken,
  MemoryPushTokenStorage,
  type PushNotificationsDriver,
} from '@/lib/push';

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

function makeOccurrence(overrides: Partial<ReminderOccurrenceItem> = {}): ReminderOccurrenceItem {
  return {
    id: 301,
    reminder_id: 51,
    tank_id: 10,
    type: 'water_test',
    label: 'Test NO3',
    title: 'Test NO3',
    due_on: '2026-12-10',
    interval_days: 7,
    state: 'pending',
    completed_at: null,
    version: 1,
    read_only: false,
    read_only_message: null,
    ...overrides,
  };
}

function makeCompleteResponse(
  occurrenceId: number,
  overrides: Partial<CompleteReminderResponse> = {}
): CompleteReminderResponse {
  return {
    completed: true,
    idempotent_replay: false,
    occurrence: makeOccurrence({
      id: occurrenceId,
      state: 'done',
      completed_at: '2026-12-10T10:00:00Z',
    }),
    next_occurrence: makeOccurrence({
      id: occurrenceId + 1,
      due_on: '2026-12-17',
      state: 'pending',
    }),
    ...overrides,
  };
}

describe('idempotencja „Zrobione” przypomnienia przez kolejkę offline (offline_outbox)', () => {
  it('zapisuje wykonanie w kolejce dla użytkownika, wysyła i usuwa po potwierdzeniu', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({
      store,
      generateId: () => '44444444-4444-4444-8444-444444444441',
      now: () => new Date('2026-12-10T10:00:00Z'),
    });
    await queue.setUser(15);

    const item = await queue.enqueueReminderComplete(301, 51, 10, {
      dueOn: '2026-12-10',
      reminderTitle: 'Test NO3',
    });

    expect(item.kind).toBe('reminder_complete');
    expect(item.userId).toBe(15);
    expect(item.idempotencyKey).toBe('44444444-4444-4444-8444-444444444441');
    expect(await queue.getPendingReminderCompleteCount(10)).toBe(1);
    expect(await queue.getPendingCount(10)).toBe(1);
    // Nie miesza się z pomiarami ani zdarzeniami zapasów.
    expect(await queue.getItemsForTank(10)).toEqual([]);
    expect(await queue.getSupplyEventItems()).toEqual([]);

    const sendReminderComplete = jest.fn(async (occurrenceId: number, _key: string) =>
      makeCompleteResponse(occurrenceId)
    );

    const result = await queue.flush({
      sendMeasurement: jest.fn(),
      sendReminderComplete,
    });

    expect(result).toEqual({
      sent: 1,
      retried: 0,
      rejected: 0,
      stoppedEarly: false,
    });
    expect(sendReminderComplete).toHaveBeenCalledTimes(1);
    expect(sendReminderComplete).toHaveBeenCalledWith(
      301,
      '44444444-4444-4444-8444-444444444441'
    );
    expect(await queue.getPendingReminderCompleteCount()).toBe(0);
  });

  it('ponawia „Zrobione” dokładnie tym samym Idempotency-Key po błędzie sieci', async () => {
    const store = new MemoryOutboxStore();
    let seq = 0;
    const queue = createOutboxQueue({
      store,
      generateId: () => {
        seq += 1;
        return `55555555-5555-4555-8555-55555555555${seq}`;
      },
      now: () => new Date('2026-12-10T10:05:00Z'),
    });
    await queue.setUser(7);

    await queue.enqueueReminderComplete(301, 51, 10, {
      dueOn: '2026-12-10',
      reminderTitle: 'Podmiana wody',
    });

    const seenKeys: string[] = [];
    const offlineSender = jest.fn(async (_occurrenceId: number, key: string) => {
      seenKeys.push(key);
      throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
    });

    const first = await queue.flush({
      sendMeasurement: jest.fn(),
      sendReminderComplete: offlineSender,
    });
    expect(first.sent).toBe(0);
    expect(first.retried).toBe(1);
    expect(first.stoppedEarly).toBe(true);
    expect(await queue.getPendingReminderCompleteCount(10)).toBe(1);

    const onlineSender = jest.fn(async (occurrenceId: number, key: string) => {
      seenKeys.push(key);
      return makeCompleteResponse(occurrenceId, { idempotent_replay: true });
    });

    const second = await queue.flush({
      sendMeasurement: jest.fn(),
      sendReminderComplete: onlineSender,
    });
    expect(second.sent).toBe(1);
    expect(second.retried).toBe(0);
    expect(await queue.getPendingReminderCompleteCount(10)).toBe(0);
    expect(seenKeys).toEqual([
      '55555555-5555-4555-8555-555555555551',
      '55555555-5555-4555-8555-555555555551',
    ]);
  });

  it('oznacza wpis jako odrzucony po 403 reminder_read_only i czyści kolejkę przy zmianie użytkownika', async () => {
    const store = new MemoryOutboxStore();
    const queue = createOutboxQueue({
      store,
      generateId: () => '66666666-6666-4666-8666-666666666661',
      now: () => new Date('2026-12-10T11:00:00Z'),
    });
    await queue.setUser(1);

    await queue.enqueueReminderComplete(302, 52, 10, {
      dueOn: '2026-12-12',
      reminderTitle: 'Nawożenie',
    });

    const rejectingSender = jest.fn(async () => {
      throw new ApiRequestError(
        403,
        'reminder_read_only',
        'To przypomnienie jest tylko do odczytu na koncie Free.'
      );
    });

    const first = await queue.flush({
      sendMeasurement: jest.fn(),
      sendReminderComplete: rejectingSender,
    });
    expect(first.rejected).toBe(1);
    expect(first.sent).toBe(0);

    const items = await queue.getReminderCompleteItems(10);
    expect(items).toHaveLength(1);
    expect(items[0]?.status).toBe('rejected');
    expect(items[0]?.lastError).toBe('To przypomnienie jest tylko do odczytu na koncie Free.');

    // Zmiana użytkownika czyści kolejkę innego konta.
    await queue.setUser(2);
    expect(await queue.getReminderCompleteItems()).toEqual([]);
  });

  it('klient API wysyła nagłówek Idempotency-Key dla wykonania przypomnienia', async () => {
    const fetchMock = jest.fn(async () =>
      makeHttpResponse(200, { data: makeCompleteResponse(301) })
    );
    const onRequestSuccess = jest.fn();
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
      onRequestSuccess,
    });

    const res = await client.completeReminderOccurrence(301, 'rem-complete-001', {
      skipSuccessHandler: true,
    });

    expect(res.completed).toBe(true);
    expect(res.next_occurrence?.due_on).toBe('2026-12-17');
    expect(onRequestSuccess).not.toHaveBeenCalled();
    expect(fetchMock).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/reminders/occurrences/301/complete',
      expect.objectContaining({
        method: 'POST',
        headers: expect.objectContaining({
          'Idempotency-Key': 'rem-complete-001',
        }),
      })
    );
  });
});

describe('mapowanie kalendarza, podpowiedzi i dziennika zbiornika', () => {
  it('wyznacza zakres dat miesiąca, przesuwa miesiące i buduje siatkę kalendarza od poniedziałku', () => {
    expect(getMonthDateRange({ year: 2026, month: 12 })).toEqual({
      from: '2026-12-01',
      to: '2026-12-31',
    });
    expect(getMonthDateRange({ year: 2026, month: 2 })).toEqual({
      from: '2026-02-01',
      to: '2026-02-28',
    });
    expect(getMonthDateRange({ year: 2028, month: 2 })).toEqual({
      from: '2028-02-01',
      to: '2028-02-29',
    });

    expect(shiftMonth({ year: 2026, month: 12 }, 1)).toEqual({ year: 2027, month: 1 });
    expect(shiftMonth({ year: 2026, month: 1 }, -1)).toEqual({ year: 2025, month: 12 });
    expect(formatMonthTitlePl({ year: 2026, month: 12 })).toBe('Grudzień 2026');

    const occurrences: ReminderOccurrenceItem[] = [
      makeOccurrence({ id: 1, due_on: '2026-12-08', state: 'pending' }), // zaległe
      makeOccurrence({ id: 2, due_on: '2026-12-10', state: 'pending' }), // dzisiaj
      makeOccurrence({ id: 3, due_on: '2026-12-10', state: 'done', completed_at: '2026-12-10T09:00:00Z' }),
    ];

    const grid = buildMonthCalendarGrid({ year: 2026, month: 12 }, occurrences, '2026-12-10');
    expect(grid.length).toBeGreaterThanOrEqual(5);
    for (const week of grid) {
      expect(week).toHaveLength(7);
    }

    // 1 grudnia 2026 to wtorek, więc pierwszy poniedziałek siatki to 2026-11-30.
    expect(grid[0]?.[0]?.dateIso).toBe('2026-11-30');
    expect(grid[0]?.[0]?.inCurrentMonth).toBe(false);
    expect(grid[0]?.[1]?.dateIso).toBe('2026-12-01');
    expect(grid[0]?.[1]?.inCurrentMonth).toBe(true);

    const flat = grid.flat();
    const dec08 = flat.find((c) => c.dateIso === '2026-12-08');
    const dec10 = flat.find((c) => c.dateIso === '2026-12-10');

    expect(dec08).toMatchObject({
      pendingCount: 1,
      overdueCount: 1,
      doneCount: 0,
      totalCount: 1,
    });
    expect(dec10).toMatchObject({
      isToday: true,
      pendingCount: 1,
      overdueCount: 0,
      doneCount: 1,
      totalCount: 2,
    });

    expect(filterOccurrencesForDay(occurrences, '2026-12-10')).toHaveLength(2);
    expect(filterOccurrencesForDay(occurrences, null)).toHaveLength(3);
  });

  it('mapuje wystąpienie przypomnienia, stany, tryb tylko do odczytu i brak danych', () => {
    const overdue = mapReminderOccurrenceView(
      makeOccurrence({
        due_on: '2026-12-05',
        interval_days: 7,
        read_only: true,
        read_only_message: 'Nadmiarowe przypomnienie tylko do odczytu.',
      }),
      { tankName: 'Salon', todayIso: '2026-12-10' }
    );
    expect(overdue.title).toBe('Test NO3');
    expect(overdue.typeLabel).toBe('Test wody');
    expect(overdue.dueOnLabel).toBe('05.12.2026');
    expect(overdue.intervalLabel).toBe('Co 7 dni');
    expect(overdue.isOverdue).toBe(true);
    expect(overdue.statusLabel).toBe('Zaległe');
    expect(overdue.readOnly).toBe(true);
    expect(overdue.readOnlyMessage).toBe('Nadmiarowe przypomnienie tylko do odczytu.');
    expect(overdue.tankName).toBe('Salon');

    const oneTimeMissing = mapReminderOccurrenceView(
      makeOccurrence({
        type: 'water_change',
        label: null,
        title: '',
        due_on: '2026-12-20',
        interval_days: null,
        state: 'pending',
      }),
      { tankName: null, todayIso: '2026-12-10' }
    );
    expect(oneTimeMissing.title).toBe('Podmiana wody');
    expect(oneTimeMissing.intervalLabel).toBe('Jednorazowe');
    expect(oneTimeMissing.statusLabel).toBe('Zaplanowane');
    expect(oneTimeMissing.tankName).toBe('brak danych');
    expect(mapReminderTypeLabel(null)).toBe('brak danych');
  });

  it('mapuje podpowiedzi przypomnień z dowodem z bazy wiedzy i waliduje formularz przypomnienia', () => {
    const rawSuggestion: ReminderSuggestionItem = {
      type: 'water_test',
      label: 'Test wody',
      sources: [
        {
          name: 'Neon Innesa',
          evidence: {
            column: 'pH',
            value: '6.8-7.5',
            record_id: 'FN0029',
            batch: 4,
            source: 'Tabela katalogu',
            text: 'pH: 6.8-7.5 (odczyt 7,9 poza zakresem)',
          },
        },
      ],
    };

    const mapped = mapReminderSuggestionView(rawSuggestion);
    expect(mapped.type).toBe('water_test');
    expect(mapped.label).toBe('Test wody');
    expect(mapped.sources[0]?.name).toBe('Neon Innesa');
    expect(mapped.allEvidence).toHaveLength(1);
    expect(mapped.allEvidence[0]?.record_id).toBe('FN0029');

    expect(
      validateReminderFormInput({
        tankId: 10,
        type: 'water_change',
        label: '  Podmiana 30%  ',
        dueOn: '2026-12-20',
        intervalDays: '7',
      })
    ).toEqual({
      ok: true,
      value: {
        tank_id: 10,
        type: 'water_change',
        label: 'Podmiana 30%',
        due_on: '2026-12-20',
        interval_days: 7,
      },
    });

    const invalid = validateReminderFormInput({
      tankId: null,
      type: 'unknown_type',
      label: 'a'.repeat(101),
      dueOn: '2026-02-31',
      intervalDays: '0',
    });
    expect(invalid.ok).toBe(false);
    if (!invalid.ok) {
      expect(invalid.errors.tank_id).toBeDefined();
      expect(invalid.errors.type).toBeDefined();
      expect(invalid.errors.label).toBeDefined();
      expect(invalid.errors.due_on).toBeDefined();
      expect(invalid.errors.interval_days).toBeDefined();
    }
  });

  it('mapuje wpisy dziennika, paginację, tryb tylko do odczytu po Pro i waliduje nowy wpis', () => {
    const entry: JournalEntryItem = {
      id: 91,
      tank_id: 10,
      entry_date: '2026-12-09',
      content: 'Podmiana 25% wody i czyszczenie prefiltra.',
      created_at: '2026-12-09T18:30:00Z',
      updated_at: '2026-12-09T18:30:00Z',
    };
    const mappedEntry = mapJournalEntryView(entry);
    expect(mappedEntry.entryDateLabel).toBe('09.12.2026');
    expect(mappedEntry.content).toBe('Podmiana 25% wody i czyszczenie prefiltra.');

    const missingContent = mapJournalEntryView({ ...entry, content: '   ', created_at: null });
    expect(missingContent.content).toBe('brak danych');
    expect(missingContent.createdAtLabel).toBe('brak danych');

    const postProMeta: JournalListMeta = {
      current_page: 2,
      per_page: 20,
      total: 35,
      last_page: 2,
      read_only: true,
      can_add: false,
      read_only_message: 'Plan Pro wygasł. Zapisane wpisy są tylko do odczytu.',
    };
    const pagination = mapJournalPaginationView(postProMeta);
    expect(pagination).toEqual({
      currentPage: 2,
      lastPage: 2,
      perPage: 20,
      total: 35,
      hasPrevious: true,
      hasNext: false,
      readOnly: true,
      canAdd: false,
      readOnlyMessage: 'Plan Pro wygasł. Zapisane wpisy są tylko do odczytu.',
    });

    expect(
      validateJournalEntryInput({
        entryDate: '2026-12-10',
        content: '  Nowe rośliny posadzone.  ',
      })
    ).toEqual({
      ok: true,
      value: {
        entry_date: '2026-12-10',
        content: 'Nowe rośliny posadzone.',
      },
    });

    const invalidJournal = validateJournalEntryInput({
      entryDate: 'nie-data',
      content: '   ',
    });
    expect(invalidJournal.ok).toBe(false);
    if (!invalidJournal.ok) {
      expect(invalidJournal.errors.entry_date).toBeDefined();
      expect(invalidJournal.errors.content).toBeDefined();
    }
  });
});

describe('rejestracja i wyrejestrowanie tokenu push Expo', () => {
  it('waliduje format tokenu Expo Push', () => {
    expect(isValidExpoPushToken('ExponentPushToken[abc-123_XYZ.9]')).toBe(true);
    expect(isValidExpoPushToken('ExpoPushToken[device-001]')).toBe(true);
    expect(isValidExpoPushToken('niepoprawny-token')).toBe(false);
    expect(isValidExpoPushToken('')).toBe(false);
    expect(isValidExpoPushToken(null)).toBe(false);
  });

  it('prosi o zgodę przy pierwszym przypomnieniu, rejestruje token przez POST /push/devices i wyrejestrowuje przy wylogowaniu', async () => {
    const fetchMock = jest.fn(async (url: string, init?: RequestInit) => {
      if (url.endsWith('/api/v1/push/devices') && init?.method === 'POST') {
        return makeHttpResponse(201, {
          data: {
            id: 88,
            expo_token: 'ExponentPushToken[device-abc-001]',
            platform: 'android',
            device_name: 'Pixel 9',
            last_used_at: '2026-12-10T10:00:00Z',
            created_at: '2026-12-10T10:00:00Z',
            updated_at: '2026-12-10T10:00:00Z',
          },
        });
      }
      if (url.endsWith('/api/v1/push/devices') && init?.method === 'DELETE') {
        return makeHttpResponse(200, {
          data: { deleted_count: 1 },
        });
      }
      return makeHttpResponse(404, { error: { code: 'not_found', message: 'Brak' } });
    });

    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
    });

    let granted = false;
    const ensureAndroidChannel = jest.fn(async () => {});
    const requestPermissions = jest.fn(async () => {
      granted = true;
      return { granted: true, canAskAgain: true };
    });
    const driver: PushNotificationsDriver = {
      isSupportedPlatform: () => 'android',
      isPhysicalDevice: () => true,
      getPermissions: jest.fn(async () => ({ granted, canAskAgain: true })),
      requestPermissions,
      getExpoPushToken: jest.fn(async () => 'ExponentPushToken[device-abc-001]'),
      ensureAndroidChannel,
    };
    const storage = new MemoryPushTokenStorage();
    const manager = createPushManager({
      driver,
      storage,
      getDeviceName: () => 'Pixel 9',
    });

    // Pierwsze przypomnienie: prośba o zgodę i rejestracja w API.
    const first = await manager.registerForReminders(client);
    expect(first).toEqual({
      status: 'registered',
      expoToken: 'ExponentPushToken[device-abc-001]',
      deviceId: 88,
    });
    expect(requestPermissions).toHaveBeenCalledTimes(1);
    expect(ensureAndroidChannel).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/push/devices',
      expect.objectContaining({
        method: 'POST',
        body: JSON.stringify({
          expo_token: 'ExponentPushToken[device-abc-001]',
          platform: 'android',
          device_name: 'Pixel 9',
        }),
      })
    );

    // Drugie przypomnienie: już zarejestrowany, bez ponownego pytania ani POST.
    const second = await manager.registerForReminders(client);
    expect(second).toEqual({
      status: 'already_registered',
      expoToken: 'ExponentPushToken[device-abc-001]',
    });
    expect(requestPermissions).toHaveBeenCalledTimes(1);
    expect(fetchMock).toHaveBeenCalledTimes(1);

    // Wylogowanie: wyrejestrowanie przez DELETE /push/devices z expo_token i wyczyszczenie pamięci lokalnej.
    const logoutResult = await manager.unregisterOnLogout(client);
    expect(logoutResult).toEqual({
      unregistered: true,
      deletedCount: 1,
    });
    expect(fetchMock).toHaveBeenLastCalledWith(
      'http://localhost:8000/api/v1/push/devices',
      expect.objectContaining({
        method: 'DELETE',
        body: JSON.stringify({
          expo_token: 'ExponentPushToken[device-abc-001]',
        }),
      })
    );
    expect(await storage.getRegisteredToken()).toBeNull();
    expect(await storage.hasPrompted()).toBe(false);
  });

  it('nie pyta ponownie po odmowie przy kolejnych przypomnieniach i kończy wylogowanie bez sieci', async () => {
    const requestPermissions = jest.fn(async () => ({ granted: false, canAskAgain: true }));
    const driver: PushNotificationsDriver = {
      isSupportedPlatform: () => 'ios',
      isPhysicalDevice: () => true,
      getPermissions: jest.fn(async () => ({ granted: false, canAskAgain: true })),
      requestPermissions,
      getExpoPushToken: jest.fn(async () => 'ExponentPushToken[never-used]'),
    };
    const storage = new MemoryPushTokenStorage();
    const apiMock = {
      registerPushDevice: jest.fn(),
      unregisterPushDeviceByToken: jest.fn(async () => {
        throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
      }),
    };
    const manager = createPushManager({
      driver,
      storage,
      getDeviceName: () => 'iPhone 15',
    });

    expect(await manager.registerForReminders(apiMock)).toEqual({ status: 'permission_denied' });
    expect(requestPermissions).toHaveBeenCalledTimes(1);
    expect(apiMock.registerPushDevice).not.toHaveBeenCalled();

    // Kolejne przypomnienie nie ponawia okna zgody.
    expect(await manager.registerForReminders(apiMock)).toEqual({ status: 'already_prompted' });
    expect(requestPermissions).toHaveBeenCalledTimes(1);

    // Wylogowanie offline czyści zapisany token bez rzucania wyjątku.
    await storage.setRegisteredToken('ExponentPushToken[offline-token]');
    const offlineLogout = await manager.unregisterOnLogout(apiMock);
    expect(offlineLogout).toEqual({ unregistered: false, deletedCount: 0 });
    expect(await storage.getRegisteredToken()).toBeNull();
  });

  it('pomija rejestrację push na nieobsługiwanej platformie lub symulatorze', async () => {
    const requestPermissions = jest.fn();
    const driver: PushNotificationsDriver = {
      isSupportedPlatform: () => null,
      isPhysicalDevice: () => false,
      getPermissions: jest.fn(),
      requestPermissions,
      getExpoPushToken: jest.fn(),
    };
    const manager = createPushManager({
      driver,
      storage: new MemoryPushTokenStorage(),
      getDeviceName: () => 'Web',
    });
    const apiMock = {
      registerPushDevice: jest.fn(),
      unregisterPushDeviceByToken: jest.fn(),
    };

    expect(await manager.registerForReminders(apiMock)).toEqual({ status: 'unsupported' });
    expect(requestPermissions).not.toHaveBeenCalled();
    expect(apiMock.registerPushDevice).not.toHaveBeenCalled();
  });
});

describe('preferencje powiadomień (kategorie, cisza nocna, dzienny limit)', () => {
  it('mapuje dane i granice z API, waliduje czas i limit oraz buduje patch bez wyłączania transakcyjnego e-maila', () => {
    const apiData: NotificationPreferencesData = {
      categories: {
        reminders: {
          email: false,
          push: true,
          transactional: false,
          decided: true,
          label: 'Przypomnienia o badaniach i pracach',
        },
        orders: {
          email: true,
          push: false,
          transactional: true,
          decided: true,
          label: 'Zamówienia i dostawy',
        },
      },
      quiet_hours: {
        enabled: true,
        start: '22:00',
        end: '08:00',
        timezone: 'Europe/Warsaw',
      },
      daily_limit: {
        limit: 2,
        max_limit: 5,
        default_limit: 3,
      },
    };

    const view = mapNotificationPreferencesView(apiData);
    expect(view.categories).toHaveLength(2);
    expect(view.categories[0]?.label).toBe('Przypomnienia o badaniach i pracach');
    expect(view.quietHoursStart).toBe('22:00');
    expect(view.quietHoursEnd).toBe('08:00');
    expect(view.timezone).toBe('Europe/Warsaw');
    expect(view.dailyLimit).toBe(2);
    expect(view.maxDailyLimit).toBe(5);
    expect(view.defaultDailyLimit).toBe(3);

    expect(isValidTimeHHMM('22:00')).toBe(true);
    expect(isValidTimeHHMM('08:30')).toBe(true);
    expect(isValidTimeHHMM('24:00')).toBe(false);
    expect(isValidTimeHHMM('8:00')).toBe(false);

    expect(validateDailyLimitInput('', 5)).toEqual({ ok: true, value: null });
    expect(validateDailyLimitInput('0', 5)).toEqual({ ok: true, value: 0 });
    expect(validateDailyLimitInput('5', 5)).toEqual({ ok: true, value: 5 });
    expect(validateDailyLimitInput('6', 5).ok).toBe(false);
    expect(validateDailyLimitInput('-1', 5).ok).toBe(false);

    const patch = buildNotificationPreferencesPatch({
      categories: view.categories,
      quietHoursEnabled: true,
      quietHoursStart: '21:30',
      quietHoursEnd: '07:30',
      dailyLimit: 2,
    });
    expect(patch).toEqual({
      categories: {
        reminders: { email: false, push: true },
        orders: { push: false },
      },
      quiet_hours: {
        enabled: true,
        start: '21:30',
        end: '07:30',
      },
      daily_limit: 2,
    });
  });
});
