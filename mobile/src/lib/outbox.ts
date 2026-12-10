import {
  ApiRequestError,
  type CreateMeasurementPayload,
  type SaveMeasurementResponse,
} from '@/lib/api';

export type OutboxStatus = 'pending' | 'rejected';

export type OutboxItem = {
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

export class MemoryOutboxStore implements OutboxStore {
  private items: OutboxItem[] = [];

  async enqueue(item: OutboxItem): Promise<void> {
    const exists = this.items.some((entry) => entry.idempotencyKey === item.idempotencyKey);
    if (!exists) {
      this.items.push({
        ...item,
        payload: { ...item.payload, values: { ...item.payload.values } },
      });
    }
  }

  async listPending(): Promise<OutboxItem[]> {
    return this.items
      .filter((entry) => entry.status === 'pending')
      .map((entry) => ({
        ...entry,
        payload: { ...entry.payload, values: { ...entry.payload.values } },
      }));
  }

  async listAll(): Promise<OutboxItem[]> {
    return this.items.map((entry) => ({
      ...entry,
      payload: { ...entry.payload, values: { ...entry.payload.values } },
    }));
  }

  async listForTank(tankId: number): Promise<OutboxItem[]> {
    return this.items
      .filter((entry) => entry.tankId === tankId)
      .map((entry) => ({
        ...entry,
        payload: { ...entry.payload, values: { ...entry.payload.values } },
      }));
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
    const item: OutboxItem = {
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

  async function runFlushOnce(sender: OutboxMeasurementSender): Promise<OutboxFlushResult> {
    const pending = mine(await store.listPending());
    const result: OutboxFlushResult = {
      sent: 0,
      retried: 0,
      rejected: 0,
      stoppedEarly: false,
    };

    for (const item of pending) {
      try {
        await sender(item.tankId, item.payload);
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

    if (pending.length > 0) {
      emitChange();
    }
    return result;
  }

  async function flush(sender: OutboxMeasurementSender): Promise<OutboxFlushResult> {
    if (activeFlush) {
      await activeFlush;
    }

    activeFlush = runFlushOnce(sender);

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

  async function getItemsForTank(tankId: number): Promise<OutboxItem[]> {
    return mine(await store.listForTank(tankId));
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
    flush,
    getPendingCount,
    getItemsForTank,
    getAllItems,
    dismissItem,
    clearAll,
    setUser,
    subscribe,
  };
}

export type OutboxQueue = ReturnType<typeof createOutboxQueue>;
