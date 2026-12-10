import * as SQLite from 'expo-sqlite';
import { Platform } from 'react-native';

import type {
  KnowledgeBundleCareItem,
  KnowledgeBundleDicts,
  KnowledgeBundleEquipmentItem,
  KnowledgeBundleFaunaItem,
  KnowledgeBundleFloraItem,
  KnowledgeBundlePayload,
  KnowledgeBundleRules,
  KnowledgeBundleSynonymTarget,
} from '@/lib/api';
import {
  buildRecordSearchText,
  CREATE_KB_TABLES_SQL,
  extractSpecEans,
  MemoryKnowledgeBundleStore,
  type KnowledgeBundleMeta,
  type KnowledgeBundleStore,
  type StoredKnowledgeBundle,
} from '@/lib/knowledgeBundle';

const DB_NAME = 'aikwarium_offline.db';

type MetaSqlRow = {
  version: string;
  variant: string;
  batch_id: number | null;
  sha256: string;
  generated_at: string;
  synced_at: string;
  dicts_json: string;
  rules_json: string;
  synonyms_json: string;
};

type RecordSqlRow = {
  area: string;
  id: string;
  payload_json: string;
};

export class SqliteKnowledgeBundleStore implements KnowledgeBundleStore {
  private dbPromise: Promise<SQLite.SQLiteDatabase> | null = null;

  private async getDb(): Promise<SQLite.SQLiteDatabase> {
    if (!this.dbPromise) {
      this.dbPromise = (async () => {
        const db = await SQLite.openDatabaseAsync(DB_NAME);
        await db.execAsync(CREATE_KB_TABLES_SQL);
        return db;
      })();
    }
    return this.dbPromise;
  }

  async getMeta(): Promise<KnowledgeBundleMeta | null> {
    const db = await this.getDb();
    const row = await db.getFirstAsync<
      Pick<MetaSqlRow, 'version' | 'variant' | 'batch_id' | 'sha256' | 'generated_at' | 'synced_at'>
    >(
      `SELECT version, variant, batch_id, sha256, generated_at, synced_at
       FROM kb_bundle_meta
       WHERE id = 1`
    );
    if (!row) {
      return null;
    }
    return {
      version: row.version,
      variant: row.variant === 'full' ? 'full' : 'basic',
      batchId: row.batch_id,
      sha256: row.sha256,
      generatedAt: row.generated_at,
      syncedAt: row.synced_at,
    };
  }

  async loadBundle(): Promise<StoredKnowledgeBundle | null> {
    const db = await this.getDb();
    const metaRow = await db.getFirstAsync<MetaSqlRow>(
      `SELECT version, variant, batch_id, sha256, generated_at, synced_at, dicts_json, rules_json, synonyms_json
       FROM kb_bundle_meta
       WHERE id = 1`
    );
    if (!metaRow) {
      return null;
    }

    const recordRows = await db.getAllAsync<RecordSqlRow>(
      `SELECT area, id, payload_json
       FROM kb_records
       ORDER BY area ASC, id ASC`
    );

    const fauna: KnowledgeBundleFaunaItem[] = [];
    const flora: KnowledgeBundleFloraItem[] = [];
    const equipment: KnowledgeBundleEquipmentItem[] = [];
    const care: KnowledgeBundleCareItem[] = [];

    for (const row of recordRows) {
      const parsed = JSON.parse(row.payload_json) as unknown;
      if (row.area === 'fauna') {
        fauna.push(parsed as KnowledgeBundleFaunaItem);
      } else if (row.area === 'flora') {
        flora.push(parsed as KnowledgeBundleFloraItem);
      } else if (row.area === 'equipment') {
        equipment.push(parsed as KnowledgeBundleEquipmentItem);
      } else if (row.area === 'care') {
        care.push(parsed as KnowledgeBundleCareItem);
      }
    }

    const variant = metaRow.variant === 'full' ? 'full' : 'basic';
    const meta: KnowledgeBundleMeta = {
      version: metaRow.version,
      variant,
      batchId: metaRow.batch_id,
      sha256: metaRow.sha256,
      generatedAt: metaRow.generated_at,
      syncedAt: metaRow.synced_at,
    };

    const payload: KnowledgeBundlePayload = {
      version: metaRow.version,
      sha256: metaRow.sha256,
      generated_at: metaRow.generated_at,
      variant,
      batch_id: metaRow.batch_id,
      dicts: JSON.parse(metaRow.dicts_json) as KnowledgeBundleDicts,
      rules: JSON.parse(metaRow.rules_json) as KnowledgeBundleRules,
      synonyms: JSON.parse(metaRow.synonyms_json) as Record<string, KnowledgeBundleSynonymTarget[]>,
      fauna,
      flora,
      equipment,
      care,
    };

    return { meta, payload };
  }

  async saveBundle(payload: KnowledgeBundlePayload, syncedAt: string): Promise<void> {
    const db = await this.getDb();
    const variant = payload.variant === 'full' ? 'full' : 'basic';

    await db.withTransactionAsync(async () => {
      await db.runAsync('DELETE FROM kb_records');

      const insertSql = `INSERT OR REPLACE INTO kb_records (
        area, id, name, latin, search_text, ean, payload_json
      ) VALUES (?, ?, ?, ?, ?, ?, ?)`;

      for (const item of payload.fauna ?? []) {
        const eans = extractSpecEans(item.spec);
        await db.runAsync(insertSql, [
          'fauna',
          item.id,
          item.name,
          item.latin,
          buildRecordSearchText([item.id, item.name, item.latin, item.kind]),
          eans[0] ?? null,
          JSON.stringify(item),
        ]);
      }

      for (const item of payload.flora ?? []) {
        const eans = extractSpecEans(item.spec);
        await db.runAsync(insertSql, [
          'flora',
          item.id,
          item.name,
          item.latin,
          buildRecordSearchText([item.id, item.name, item.latin, item.plant_zone, item.difficulty]),
          eans[0] ?? null,
          JSON.stringify(item),
        ]);
      }

      for (const item of payload.equipment ?? []) {
        const eans = extractSpecEans(item.spec);
        await db.runAsync(insertSql, [
          'equipment',
          item.id,
          item.name,
          null,
          buildRecordSearchText([
            item.id,
            item.name,
            item.category,
            item.kind,
            item.producer,
            item.brand,
          ]),
          eans[0] ?? null,
          JSON.stringify(item),
        ]);
      }

      for (const item of payload.care ?? []) {
        const eans = extractSpecEans(item.spec);
        await db.runAsync(insertSql, [
          'care',
          item.id,
          item.name,
          null,
          buildRecordSearchText([
            item.id,
            item.name,
            item.producer,
            item.brand,
            item.task_category,
            item.task_kind,
            item.domain,
          ]),
          eans[0] ?? null,
          JSON.stringify(item),
        ]);
      }

      await db.runAsync(
        `INSERT OR REPLACE INTO kb_bundle_meta (
          id, version, variant, batch_id, sha256, generated_at, synced_at, dicts_json, rules_json, synonyms_json
        ) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
        [
          payload.version,
          variant,
          payload.batch_id,
          payload.sha256,
          payload.generated_at,
          syncedAt,
          JSON.stringify(payload.dicts),
          JSON.stringify(payload.rules),
          JSON.stringify(payload.synonyms ?? {}),
        ]
      );
    });
  }

  async clear(): Promise<void> {
    const db = await this.getDb();
    await db.withTransactionAsync(async () => {
      await db.runAsync('DELETE FROM kb_records');
      await db.runAsync('DELETE FROM kb_bundle_meta');
    });
  }
}

export function createDefaultKnowledgeBundleStore(): KnowledgeBundleStore {
  if (Platform.OS === 'web') {
    return new MemoryKnowledgeBundleStore();
  }

  const sqliteStore = new SqliteKnowledgeBundleStore();
  const fallbackStore = new MemoryKnowledgeBundleStore();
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
    getMeta: () => withFallback(() => sqliteStore.getMeta(), () => fallbackStore.getMeta()),
    loadBundle: () =>
      withFallback(() => sqliteStore.loadBundle(), () => fallbackStore.loadBundle()),
    saveBundle: (payload, syncedAt) =>
      withFallback(
        () => sqliteStore.saveBundle(payload, syncedAt),
        () => fallbackStore.saveBundle(payload, syncedAt)
      ),
    clear: () => withFallback(() => sqliteStore.clear(), () => fallbackStore.clear()),
  };
}
