import {
  ApiRequestError,
  type CompleteReminderResponse,
  type CreateMeasurementPayload,
  type CreateSupplyEventPayload,
  type RecordSupplyEventResponse,
  type SaveMeasurementResponse,
  type SupplyEventKindValue,
} from '@/lib/api';

export type OutboxStatus = 'pending' | 'rejected';

export type OutboxKind = 'measurement' | 'supply_event' | 'reminder_complete';

export type MeasurementOutboxItem = {
  idempotencyKey: string;
  userId: number | null;
  kind: 'measurement';
  tankId: number;
  measuredAt: string;
  payload: CreateMeasurementPayload;
  status: OutboxStatus;
  attempts: number;
  lastError: string | null;
  createdAt: string;
  updatedAt: string;
};

export type SupplyEventOutboxItem = {
  idempotencyKey: string;
  userId: number | null;
  kind: 'supply_event';
  tankId: number;
  supplyId: number;
  supplyName: string | null;
  occurredAt: string;
  measuredAt: string;
  payload: CreateSupplyEventPayload;
  status: OutboxStatus;
  attempts: number;
  lastError: string | null;
  createdAt: string;
  updatedAt: string;
};

export type ReminderCompleteOutboxItem = {
  idempotencyKey: string;
  userId: number | null;
  kind: 'reminder_complete';
  tankId: number;
  reminderId: number;
  occurrenceId: number;
  reminderTitle: string | null;
  dueOn: string;
  occurredAt: string;
  measuredAt: string;
  payload: {
    idempotency_key: string;
  };
  status: OutboxStatus;
  attempts: number;
  lastError: string | null;
  createdAt: string;
  updatedAt: string;
};

export type OutboxItem = MeasurementOutboxItem | SupplyEventOutboxItem | ReminderCompleteOutboxItem;

export type OutboxStore = {
  enqueue(item: OutboxItem): Promise<void>;
  listPending(): Promise<OutboxItem[]>;
  listAll(): Promise<OutboxItem[]>;
  listForTank(tankId: number): Promise<OutboxItem[]>;
  countPending(tankId?: number): Promise<number>;
  remove(idempotencyKey: string): Promise<void>;
  markRetry(idempotencyKey: string, errorMessage: string, updatedAt: string): Promise<void>;
  markRejected(idempotencyKey: string, errorMessage: string, updatedAt: string): Promise<void>;
  clearAll(): Promise<void>;
  clearExceptUser(userId: number): Promise<void>;
};

export type OutboxFlushResult = {
  sent: number;
  retried: number;
  rejected: number;
  stoppedEarly: boolean;
};

export type OutboxMeasurementSender = (
  tankId: number,
  payload: CreateMeasurementPayload
) => Promise<SaveMeasurementResponse>;

export type OutboxSupplyEventSender = (
  supplyId: number,
  payload: CreateSupplyEventPayload
) => Promise<RecordSupplyEventResponse>;

export type OutboxReminderCompleteSender = (
  occurrenceId: number,
  idempotencyKey: string
) => Promise<CompleteReminderResponse>;

export type OutboxSenders = {
  sendMeasurement: OutboxMeasurementSender;
  sendSupplyEvent?: OutboxSupplyEventSender;
  sendReminderComplete?: OutboxReminderCompleteSender;
};

export type OutboxFlushTarget = OutboxMeasurementSender | OutboxSenders;

export const CREATE_OUTBOX_TABLE_SQL = `
CREATE TABLE IF NOT EXISTS offline_outbox (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  idempotency_key TEXT NOT NULL UNIQUE,
  user_id INTEGER,
  kind TEXT NOT NULL,
  tank_id INTEGER NOT NULL,
  measured_at TEXT NOT NULL,
  payload_json TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'pending',
  attempts INTEGER NOT NULL DEFAULT 0,
  last_error TEXT,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);
`;

export function generateUuidV4(randomFn: () => number = Math.random): string {
  const bytes = new Array<number>(16);
  for (let i = 0; i < 16; i += 1) {
    bytes[i] = Math.floor(randomFn() * 256) & 0xff;
  }
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;

  const hex = bytes.map((b) => b.toString(16).padStart(2, '0'));
  return [
    hex.slice(0, 4).join(''),
    hex.slice(4, 6).join(''),
    hex.slice(6, 8).join(''),
    hex.slice(8, 10).join(''),
    hex.slice(10, 16).join(''),
  ].join('-');
}

export function classifyOutboxError(error: unknown): 'retry' | 'reject' {
  if (!(error instanceof ApiRequestError)) {
    return 'retry';
  }
  if (error.status === 0 || error.status >= 500) {
    return 'retry';
  }
  if (error.status === 401 || error.status === 408 || error.status === 429) {
    return 'retry';
  }
  if (error.status >= 400 && error.status < 500) {
    return 'reject';
  }
  return 'retry';
}

export function formatOutboxErrorMessage(error: unknown): string {
  if (error instanceof ApiRequestError) {
    const firstFieldMessage = Object.values(error.fieldErrors)[0]?.[0];
    if (firstFieldMessage && firstFieldMessage.trim() !== '') {
      return firstFieldMessage.trim();
    }
    if (error.message && error.message.trim() !== '') {
      return error.message.trim();
    }
  }
  if (error instanceof Error && error.message.trim() !== '') {
    return error.message.trim();
  }
  return 'Brak połączenia';
}

function cloneOutboxItem(item: OutboxItem): OutboxItem {
  if (item.kind === 'supply_event') {
    return {
      ...item,
      payload: { ...item.payload },
    };
  }
  if (item.kind === 'reminder_complete') {
    return {
      ...item,
      payload: { ...item.payload },
    };
  }
  return {
    ...item,
    payload: { ...item.payload, values: { ...item.payload.values } },
  };
}

export class MemoryOutboxStore implements OutboxStore {
  private items: OutboxItem[] = [];

  async enqueue(item: OutboxItem): Promise<void> {
    const exists = this.items.some((entry) => entry.idempotencyKey === item.idempotencyKey);
    if (!exists) {
      this.items.push(cloneOutboxItem(item));
    }
  }

  async listPending(): Promise<OutboxItem[]> {
    return this.items.filter((entry) => entry.status === 'pending').map(cloneOutboxItem);
  }

  async listAll(): Promise<OutboxItem[]> {
    return this.items.map(cloneOutboxItem);
  }

  async listForTank(tankId: number): Promise<OutboxItem[]> {
    return this.items.filter((entry) => entry.tankId === tankId).map(cloneOutboxItem);
  }

  async countPending(tankId?: number): Promise<number> {
    return this.items.filter(
      (entry) => entry.status === 'pending' && (tankId === undefined || entry.tankId === tankId)
    ).length;
  }

  async remove(idempotencyKey: string): Promise<void> {
    this.items = this.items.filter((entry) => entry.idempotencyKey !== idempotencyKey);
  }

  async markRetry(idempotencyKey: string, errorMessage: string, updatedAt: string): Promise<void> {
    this.items = this.items.map((entry) =>
      entry.idempotencyKey === idempotencyKey
        ? {
            ...entry,
            status: 'pending',
            attempts: entry.attempts + 1,
            lastError: errorMessage,
            updatedAt,
          }
        : entry
    );
  }

  async markRejected(
    idempotencyKey: string,
    errorMessage: string,
    updatedAt: string
  ): Promise<void> {
    this.items = this.items.map((entry) =>
      entry.idempotencyKey === idempotencyKey
        ? {
            ...entry,
            status: 'rejected',
            attempts: entry.attempts + 1,
            lastError: errorMessage,
            updatedAt,
          }
        : entry
    );
  }

  async clearAll(): Promise<void> {
    this.items = [];
  }

  async clearExceptUser(userId: number): Promise<void> {
    this.items = this.items.filter((entry) => entry.userId === userId);
  }
}

export type OutboxQueueOptions = {
  store: OutboxStore;
  generateId?: () => string;
  now?: () => Date;
};

export function createOutboxQueue(options: OutboxQueueOptions) {
  const { store } = options;
  const generateId = options.generateId ?? (() => generateUuidV4());
  const now = options.now ?? (() => new Date());
  const listeners = new Set<() => void>();
  let activeFlush: Promise<OutboxFlushResult> | null = null;
  let currentUserId: number | null = null;
  const mine = (items: OutboxItem[]) =>
    currentUserId === null ? [] : items.filter((entry) => entry.userId === currentUserId);

  function emitChange() {
    for (const listener of listeners) {
      listener();
    }
  }

  async function enqueueMeasurement(
    tankId: number,
    input: {
      measuredAt: string;
      method?: CreateMeasurementPayload['method'];
      values: CreateMeasurementPayload['values'];
      idempotencyKey?: string;
    }
  ): Promise<OutboxItem> {
    const idempotencyKey = input.idempotencyKey ?? generateId();
    const timestamp = now().toISOString();
    const payload: CreateMeasurementPayload = {
      idempotency_key: idempotencyKey,
      measured_at: input.measuredAt,
      method: input.method ?? null,
      values: input.values,
    };

    if (currentUserId === null) {
      throw new Error('Brak zalogowanego użytkownika.');
    }
    const item: MeasurementOutboxItem = {
      idempotencyKey,
      userId: currentUserId,
      kind: 'measurement',
      tankId,
      measuredAt: input.measuredAt,
      payload,
      status: 'pending',
      attempts: 0,
      lastError: null,
      createdAt: timestamp,
      updatedAt: timestamp,
    };

    await store.enqueue(item);
    emitChange();
    return item;
  }

  async function enqueueSupplyEvent(
    supplyId: number,
    tankId: number,
    input: {
      kind: SupplyEventKindValue;
      occurredAt?: string;
      supplyName?: string | null;
      idempotencyKey?: string;
    }
  ): Promise<SupplyEventOutboxItem> {
    if (currentUserId === null) {
      throw new Error('Brak zalogowanego użytkownika.');
    }
    const idempotencyKey = input.idempotencyKey ?? generateId();
    const timestamp = now().toISOString();
    const occurredAt = input.occurredAt ?? timestamp;
    const payload: CreateSupplyEventPayload = {
      kind: input.kind,
      idempotency_key: idempotencyKey,
      occurred_at: occurredAt,
      source: 'manual',
    };

    const item: SupplyEventOutboxItem = {
      idempotencyKey,
      userId: currentUserId,
      kind: 'supply_event',
      tankId,
      supplyId,
      supplyName: input.supplyName ?? null,
      occurredAt,
      measuredAt: occurredAt,
      payload,
      status: 'pending',
      attempts: 0,
      lastError: null,
      createdAt: timestamp,
      updatedAt: timestamp,
    };

    await store.enqueue(item);
    emitChange();
    return item;
  }

  async function enqueueReminderComplete(
    occurrenceId: number,
    reminderId: number,
    tankId: number,
    input: {
      dueOn: string;
      reminderTitle?: string | null;
      occurredAt?: string;
      idempotencyKey?: string;
    }
  ): Promise<ReminderCompleteOutboxItem> {
    if (currentUserId === null) {
      throw new Error('Brak zalogowanego użytkownika.');
    }
    const idempotencyKey = input.idempotencyKey ?? generateId();
    const timestamp = now().toISOString();
    const occurredAt = input.occurredAt ?? timestamp;

    const item: ReminderCompleteOutboxItem = {
      idempotencyKey,
      userId: currentUserId,
      kind: 'reminder_complete',
      tankId,
      reminderId,
      occurrenceId,
      reminderTitle: input.reminderTitle ?? null,
      dueOn: input.dueOn,
      occurredAt,
      measuredAt: occurredAt,
      payload: {
        idempotency_key: idempotencyKey,
      },
      status: 'pending',
      attempts: 0,
      lastError: null,
      createdAt: timestamp,
      updatedAt: timestamp,
    };

    await store.enqueue(item);
    emitChange();
    return item;
  }

  async function runFlushOnce(target: OutboxFlushTarget): Promise<OutboxFlushResult> {
    const senders: OutboxSenders =
      typeof target === 'function' ? { sendMeasurement: target } : target;
    const pending = mine(await store.listPending());
    const result: OutboxFlushResult = {
      sent: 0,
      retried: 0,
      rejected: 0,
      stoppedEarly: false,
    };

    let processed = 0;

    for (const item of pending) {
      if (item.kind === 'supply_event' && !senders.sendSupplyEvent) {
        continue;
      }
      if (item.kind === 'reminder_complete' && !senders.sendReminderComplete) {
        continue;
      }

      processed += 1;
      try {
        if (item.kind === 'supply_event') {
          await senders.sendSupplyEvent!(item.supplyId, item.payload);
        } else if (item.kind === 'reminder_complete') {
          await senders.sendReminderComplete!(item.occurrenceId, item.payload.idempotency_key);
        } else {
          await senders.sendMeasurement(item.tankId, item.payload);
        }
        await store.remove(item.idempotencyKey);
        result.sent += 1;
      } catch (error) {
        const decision = classifyOutboxError(error);
        const message = formatOutboxErrorMessage(error);
        const updatedAt = now().toISOString();

        if (decision === 'reject') {
          await store.markRejected(item.idempotencyKey, message, updatedAt);
          result.rejected += 1;
        } else {
          await store.markRetry(item.idempotencyKey, message, updatedAt);
          result.retried += 1;
          if (
            !(error instanceof ApiRequestError) ||
            error.status === 0 ||
            error.status === 401 ||
            error.status === 429
          ) {
            result.stoppedEarly = true;
            break;
          }
        }
      }
    }

    if (processed > 0) {
      emitChange();
    }
    return result;
  }

  async function flush(target: OutboxFlushTarget): Promise<OutboxFlushResult> {
    if (activeFlush) {
      await activeFlush;
    }

    activeFlush = runFlushOnce(target);

    try {
      return await activeFlush;
    } finally {
      activeFlush = null;
    }
  }

  async function getPendingCount(tankId?: number): Promise<number> {
    return mine(await store.listPending()).filter(
      (entry) => tankId === undefined || entry.tankId === tankId
    ).length;
  }

  async function getItemsForTank(tankId: number): Promise<MeasurementOutboxItem[]> {
    return mine(await store.listForTank(tankId)).filter(
      (entry): entry is MeasurementOutboxItem => entry.kind === 'measurement'
    );
  }

  async function getSupplyEventItems(supplyId?: number): Promise<SupplyEventOutboxItem[]> {
    return mine(await store.listAll()).filter(
      (entry): entry is SupplyEventOutboxItem =>
        entry.kind === 'supply_event' &&
        (supplyId === undefined || entry.supplyId === supplyId)
    );
  }

  async function getPendingSupplyEventCount(supplyId?: number): Promise<number> {
    return mine(await store.listPending()).filter(
      (entry) =>
        entry.kind === 'supply_event' &&
        (supplyId === undefined || entry.supplyId === supplyId)
    ).length;
  }

  async function getReminderCompleteItems(tankId?: number): Promise<ReminderCompleteOutboxItem[]> {
    return mine(await store.listAll()).filter(
      (entry): entry is ReminderCompleteOutboxItem =>
        entry.kind === 'reminder_complete' && (tankId === undefined || entry.tankId === tankId)
    );
  }

  async function getPendingReminderCompleteCount(tankId?: number): Promise<number> {
    return mine(await store.listPending()).filter(
      (entry) =>
        entry.kind === 'reminder_complete' && (tankId === undefined || entry.tankId === tankId)
    ).length;
  }

  async function getAllItems(): Promise<OutboxItem[]> {
    return mine(await store.listAll());
  }

  async function dismissItem(idempotencyKey: string): Promise<void> {
    await store.remove(idempotencyKey);
    emitChange();
  }

  async function clearAll(): Promise<void> {
    await store.clearAll();
    emitChange();
  }

  // Ustawia bieżącego użytkownika i usuwa wpisy innych użytkowników (null = brak sesji, czyści wszystko).
  async function setUser(userId: number | null): Promise<void> {
    currentUserId = userId;
    if (userId === null) {
      await store.clearAll();
    } else {
      await store.clearExceptUser(userId);
    }
    emitChange();
  }

  function subscribe(listener: () => void): () => void {
    listeners.add(listener);
    return () => {
      listeners.delete(listener);
    };
  }

  return {
    enqueueMeasurement,
    enqueueSupplyEvent,
    enqueueReminderComplete,
    flush,
    getPendingCount,
    getItemsForTank,
    getSupplyEventItems,
    getPendingSupplyEventCount,
    getReminderCompleteItems,
    getPendingReminderCompleteCount,
    getAllItems,
    dismissItem,
    clearAll,
    setUser,
    subscribe,
  };
}

export type OutboxQueue = ReturnType<typeof createOutboxQueue>;
