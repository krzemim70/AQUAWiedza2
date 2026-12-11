import * as SQLite from 'expo-sqlite';
import { Platform } from 'react-native';

import type { CreateMeasurementPayload, CreateSupplyEventPayload } from '@/lib/api';
import {
  CREATE_OUTBOX_TABLE_SQL,
  MemoryOutboxStore,
  type OutboxItem,
  type OutboxStore,
} from '@/lib/outbox';

const DB_NAME = 'aikwarium_offline.db';

type OutboxSqlRow = {
  idempotency_key: string;
  user_id: number | null;
  kind: string;
  tank_id: number;
  measured_at: string;
  payload_json: string;
  status: string;
  attempts: number;
  last_error: string | null;
  created_at: string;
  updated_at: string;
};

type StoredSupplyEventEnvelope = {
  supply_id: number;
  supply_name: string | null;
  payload: CreateSupplyEventPayload;
};

type StoredReminderCompleteEnvelope = {
  reminder_id: number;
  occurrence_id: number;
  reminder_title: string | null;
  due_on: string;
  payload: {
    idempotency_key: string;
  };
};

function serializeOutboxPayload(item: OutboxItem): string {
  if (item.kind === 'supply_event') {
    const envelope: StoredSupplyEventEnvelope = {
      supply_id: item.supplyId,
      supply_name: item.supplyName,
      payload: item.payload,
    };
    return JSON.stringify(envelope);
  }
  if (item.kind === 'reminder_complete') {
    const envelope: StoredReminderCompleteEnvelope = {
      reminder_id: item.reminderId,
      occurrence_id: item.occurrenceId,
      reminder_title: item.reminderTitle,
      due_on: item.dueOn,
      payload: item.payload,
    };
    return JSON.stringify(envelope);
  }
  return JSON.stringify(item.payload);
}

function rowToOutboxItem(row: OutboxSqlRow): OutboxItem {
  const status = row.status === 'rejected' ? 'rejected' : 'pending';
  if (row.kind === 'supply_event') {
    const envelope = JSON.parse(row.payload_json) as StoredSupplyEventEnvelope;
    return {
      idempotencyKey: row.idempotency_key,
      userId: row.user_id,
      kind: 'supply_event',
      tankId: row.tank_id,
      supplyId: envelope.supply_id,
      supplyName: envelope.supply_name ?? null,
      occurredAt: row.measured_at,
      measuredAt: row.measured_at,
      payload: envelope.payload,
      status,
      attempts: row.attempts,
      lastError: row.last_error,
      createdAt: row.created_at,
      updatedAt: row.updated_at,
    };
  }
  if (row.kind === 'reminder_complete') {
    const envelope = JSON.parse(row.payload_json) as StoredReminderCompleteEnvelope;
    return {
      idempotencyKey: row.idempotency_key,
      userId: row.user_id,
      kind: 'reminder_complete',
      tankId: row.tank_id,
      reminderId: envelope.reminder_id,
      occurrenceId: envelope.occurrence_id,
      reminderTitle: envelope.reminder_title ?? null,
      dueOn: envelope.due_on,
      occurredAt: row.measured_at,
      measuredAt: row.measured_at,
      payload: envelope.payload,
      status,
      attempts: row.attempts,
      lastError: row.last_error,
      createdAt: row.created_at,
      updatedAt: row.updated_at,
    };
  }

  const payload = JSON.parse(row.payload_json) as CreateMeasurementPayload;
  return {
    idempotencyKey: row.idempotency_key,
    userId: row.user_id,
    kind: 'measurement',
    tankId: row.tank_id,
    measuredAt: row.measured_at,
    payload,
    status,
    attempts: row.attempts,
    lastError: row.last_error,
    createdAt: row.created_at,
    updatedAt: row.updated_at,
  };
}

export class SqliteOutboxStore implements OutboxStore {
  private dbPromise: Promise<SQLite.SQLiteDatabase> | null = null;

  private async getDb(): Promise<SQLite.SQLiteDatabase> {
    if (!this.dbPromise) {
      this.dbPromise = (async () => {
        const db = await SQLite.openDatabaseAsync(DB_NAME);
        await db.execAsync(CREATE_OUTBOX_TABLE_SQL);
        const columns = await db.getAllAsync<{ name: string }>('PRAGMA table_info(offline_outbox)');
        if (!columns.some((column) => column.name === 'user_id')) {
          await db.execAsync('ALTER TABLE offline_outbox ADD COLUMN user_id INTEGER');
        }
        // Wpisy sprzed migracji nie mają właściciela, więc nie wolno ich wysłać.
        await db.execAsync('DELETE FROM offline_outbox WHERE user_id IS NULL');
        return db;
      })();
    }
    return this.dbPromise;
  }

  async enqueue(item: OutboxItem): Promise<void> {
    const db = await this.getDb();
    await db.runAsync(
      `INSERT OR IGNORE INTO offline_outbox (
        idempotency_key,
        user_id,
        kind,
        tank_id,
        measured_at,
        payload_json,
        status,
        attempts,
        last_error,
        created_at,
        updated_at
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
      [
        item.idempotencyKey,
        item.userId,
        item.kind,
        item.tankId,
        item.measuredAt,
        serializeOutboxPayload(item),
        item.status,
        item.attempts,
        item.lastError,
        item.createdAt,
        item.updatedAt,
      ]
    );
  }

  async listPending(): Promise<OutboxItem[]> {
    const db = await this.getDb();
    const rows = await db.getAllAsync<OutboxSqlRow>(
      `SELECT idempotency_key, user_id, kind, tank_id, measured_at, payload_json, status, attempts, last_error, created_at, updated_at
       FROM offline_outbox
       WHERE status = 'pending'
       ORDER BY id ASC`
    );
    return rows.map(rowToOutboxItem);
  }

  async listAll(): Promise<OutboxItem[]> {
    const db = await this.getDb();
    const rows = await db.getAllAsync<OutboxSqlRow>(
      `SELECT idempotency_key, user_id, kind, tank_id, measured_at, payload_json, status, attempts, last_error, created_at, updated_at
       FROM offline_outbox
       ORDER BY id ASC`
    );
    return rows.map(rowToOutboxItem);
  }

  async listForTank(tankId: number): Promise<OutboxItem[]> {
    const db = await this.getDb();
    const rows = await db.getAllAsync<OutboxSqlRow>(
      `SELECT idempotency_key, user_id, kind, tank_id, measured_at, payload_json, status, attempts, last_error, created_at, updated_at
       FROM offline_outbox
       WHERE tank_id = ?
       ORDER BY id ASC`,
      [tankId]
    );
    return rows.map(rowToOutboxItem);
  }

  async countPending(tankId?: number): Promise<number> {
    const db = await this.getDb();
    const row =
      tankId === undefined
        ? await db.getFirstAsync<{ count: number }>(
            `SELECT COUNT(*) AS count FROM offline_outbox WHERE status = 'pending'`
          )
        : await db.getFirstAsync<{ count: number }>(
            `SELECT COUNT(*) AS count FROM offline_outbox WHERE status = 'pending' AND tank_id = ?`,
            [tankId]
          );
    return row?.count ?? 0;
  }

  async remove(idempotencyKey: string): Promise<void> {
    const db = await this.getDb();
    await db.runAsync(`DELETE FROM offline_outbox WHERE idempotency_key = ?`, [idempotencyKey]);
  }

  async markRetry(idempotencyKey: string, errorMessage: string, updatedAt: string): Promise<void> {
    const db = await this.getDb();
    await db.runAsync(
      `UPDATE offline_outbox
       SET status = 'pending', attempts = attempts + 1, last_error = ?, updated_at = ?
       WHERE idempotency_key = ?`,
      [errorMessage, updatedAt, idempotencyKey]
    );
  }

  async markRejected(
    idempotencyKey: string,
    errorMessage: string,
    updatedAt: string
  ): Promise<void> {
    const db = await this.getDb();
    await db.runAsync(
      `UPDATE offline_outbox
       SET status = 'rejected', attempts = attempts + 1, last_error = ?, updated_at = ?
       WHERE idempotency_key = ?`,
      [errorMessage, updatedAt, idempotencyKey]
    );
  }

  async clearAll(): Promise<void> {
    const db = await this.getDb();
    await db.runAsync(`DELETE FROM offline_outbox`);
  }

  async clearExceptUser(userId: number): Promise<void> {
    const db = await this.getDb();
    await db.runAsync(`DELETE FROM offline_outbox WHERE user_id IS NULL OR user_id != ?`, [userId]);
  }
}

export function createDefaultOutboxStore(): OutboxStore {
  if (Platform.OS === 'web') {
    return new MemoryOutboxStore();
  }
  const sqliteStore = new SqliteOutboxStore();
  const fallbackStore = new MemoryOutboxStore();
  let useFallback = false;

  async function withFallback<T>(
    sqliteAction: () => Promise<T>,
    memoryAction: () => Promise<T>
  ): Promise<T> {
    if (useFallback) {
      return memoryAction();
    }
    try {
      return await sqliteAction();
    } catch {
      useFallback = true;
      return memoryAction();
    }
  }

  return {
    enqueue: (item) =>
      withFallback(() => sqliteStore.enqueue(item), () => fallbackStore.enqueue(item)),
    listPending: () =>
      withFallback(() => sqliteStore.listPending(), () => fallbackStore.listPending()),
    listAll: () => withFallback(() => sqliteStore.listAll(), () => fallbackStore.listAll()),
    listForTank: (tankId) =>
      withFallback(() => sqliteStore.listForTank(tankId), () => fallbackStore.listForTank(tankId)),
    countPending: (tankId) =>
      withFallback(
        () => sqliteStore.countPending(tankId),
        () => fallbackStore.countPending(tankId)
      ),
    remove: (key) => withFallback(() => sqliteStore.remove(key), () => fallbackStore.remove(key)),
    markRetry: (key, message, updatedAt) =>
      withFallback(
        () => sqliteStore.markRetry(key, message, updatedAt),
        () => fallbackStore.markRetry(key, message, updatedAt)
      ),
    markRejected: (key, message, updatedAt) =>
      withFallback(
        () => sqliteStore.markRejected(key, message, updatedAt),
        () => fallbackStore.markRejected(key, message, updatedAt)
      ),
    clearAll: () => withFallback(() => sqliteStore.clearAll(), () => fallbackStore.clearAll()),
    clearExceptUser: (userId) =>
      withFallback(
        () => sqliteStore.clearExceptUser(userId),
        () => fallbackStore.clearExceptUser(userId)
      ),
  };
}
