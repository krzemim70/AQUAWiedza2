import {
  ApiRequestError,
  type CatalogAreaValue,
  type CatalogPhotoItem,
  type CatalogRecordDetail,
  type CatalogSearchHitItem,
  type EvidenceItem,
  type KnowledgeBundleCareItem,
  type KnowledgeBundleDictBand,
  type KnowledgeBundleEquipmentItem,
  type KnowledgeBundleFaunaItem,
  type KnowledgeBundleFloraItem,
  type KnowledgeBundleDownloadResult,
  type KnowledgeBundleManifest,
  type KnowledgeBundlePayload,
  type KnowledgeBundleSpec,
  type KnowledgeBundleVariant,
} from '@/lib/api';
import { displayOrMissing } from '@/lib/plan';

export type KnowledgeBundleMeta = {
  version: string;
  variant: KnowledgeBundleVariant;
  batchId: number | null;
  sha256: string;
  generatedAt: string;
  syncedAt: string;
};

export type StoredKnowledgeBundle = {
  meta: KnowledgeBundleMeta;
  payload: KnowledgeBundlePayload;
};

export type KnowledgeBundleStore = {
  getMeta(): Promise<KnowledgeBundleMeta | null>;
  loadBundle(): Promise<StoredKnowledgeBundle | null>;
  saveBundle(payload: KnowledgeBundlePayload, syncedAt: string): Promise<void>;
  clear(): Promise<void>;
};

export type BundleSyncDecision =
  | {
      action: 'skip';
      reason: 'up_to_date';
      targetVariant: KnowledgeBundleVariant;
    }
  | {
      action: 'download';
      reason: 'missing' | 'version_changed' | 'variant_changed';
      targetVariant: KnowledgeBundleVariant;
    };

export type BundleSyncStatus =
  | 'up_to_date'
  | 'updated'
  | 'kept_basic'
  | 'fallback_basic'
  | 'offline_cached'
  | 'unavailable';

export type BundleSyncResult = {
  status: BundleSyncStatus;
  meta: KnowledgeBundleMeta | null;
};

export type LocalCatalogSearchResult = {
  hits: CatalogSearchHitItem[];
  tooShort: boolean;
  minChars: number;
  total: number;
};

export const CREATE_KB_TABLES_SQL = `
CREATE TABLE IF NOT EXISTS kb_bundle_meta (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  version TEXT NOT NULL,
  variant TEXT NOT NULL,
  batch_id INTEGER,
  sha256 TEXT NOT NULL,
  generated_at TEXT NOT NULL,
  synced_at TEXT NOT NULL,
  dicts_json TEXT NOT NULL,
  rules_json TEXT NOT NULL,
  synonyms_json TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS kb_records (
  area TEXT NOT NULL,
  id TEXT NOT NULL,
  name TEXT NOT NULL,
  latin TEXT,
  search_text TEXT NOT NULL,
  ean TEXT,
  payload_json TEXT NOT NULL,
  PRIMARY KEY (area, id)
);
CREATE INDEX IF NOT EXISTS idx_kb_records_area ON kb_records (area);
CREATE INDEX IF NOT EXISTS idx_kb_records_ean ON kb_records (ean);
`;

const AREA_LABELS: Record<string, string> = {
  fauna: 'Fauna',
  flora: 'Rośliny',
  equipment: 'Sprzęt',
  care: 'Pielęgnacja',
  decorations: 'Dekoracje',
};

const POLISH_CHAR_MAP: Record<string, string> = {
  ą: 'a',
  ć: 'c',
  ę: 'e',
  ł: 'l',
  ń: 'n',
  ó: 'o',
  ś: 's',
  ź: 'z',
  ż: 'z',
  Ą: 'a',
  Ć: 'c',
  Ę: 'e',
  Ł: 'l',
  Ń: 'n',
  Ó: 'o',
  Ś: 's',
  Ź: 'z',
  Ż: 'z',
};

export function foldPolish(text: string): string {
  const mapped = text.replace(/[ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/g, (ch) => POLISH_CHAR_MAP[ch] ?? ch);
  return mapped
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase();
}

export function normalizeSearchText(text: string): string {
  return foldPolish(text)
    .replace(/[^a-z0-9]+/g, ' ')
    .trim();
}

export function mapCatalogAreaLabel(area?: string | null): string {
  if (typeof area !== 'string' || area.trim() === '') {
    return 'brak danych';
  }
  const key = area.trim().toLowerCase();
  return AREA_LABELS[key] ?? area.trim();
}

export function mapBundleVariantLabel(variant?: KnowledgeBundleVariant | string | null): string {
  if (variant === 'full') {
    return 'pełna (Pro)';
  }
  if (variant === 'basic') {
    return 'podstawowa';
  }
  return 'brak danych';
}

export function extractSpecEans(spec?: KnowledgeBundleSpec | null): string[] {
  if (!spec) {
    return [];
  }
  const eans = new Set<string>();
  if (typeof spec.ean === 'string' && spec.ean.trim() !== '') {
    eans.add(spec.ean.trim());
  }
  const rawPackages = spec.attributes?.packages;
  if (Array.isArray(rawPackages)) {
    for (const pkg of rawPackages) {
      if (pkg && typeof pkg === 'object' && 'ean' in pkg) {
        const value = (pkg as { ean?: unknown }).ean;
        if (typeof value === 'string' && value.trim() !== '') {
          eans.add(value.trim());
        }
      }
    }
  }
  return Array.from(eans);
}

export function buildRecordSearchText(parts: Array<string | null | undefined>): string {
  return normalizeSearchText(
    parts.filter((part): part is string => typeof part === 'string' && part.trim() !== '').join(' ')
  );
}

export function buildBundleMeta(
  payload: KnowledgeBundlePayload,
  syncedAt: string
): KnowledgeBundleMeta {
  return {
    version: payload.version,
    variant: payload.variant === 'full' ? 'full' : 'basic',
    batchId: payload.batch_id ?? null,
    sha256: payload.sha256,
    generatedAt: payload.generated_at,
    syncedAt,
  };
}

export function decideBundleUpdate(
  localMeta: KnowledgeBundleMeta | null,
  remoteManifest: Pick<KnowledgeBundleManifest, 'version' | 'variant'>
): BundleSyncDecision {
  const targetVariant: KnowledgeBundleVariant =
    remoteManifest.variant === 'full' ? 'full' : 'basic';

  if (!localMeta) {
    return {
      action: 'download',
      reason: 'missing',
      targetVariant,
    };
  }

  if (localMeta.version === remoteManifest.version && localMeta.variant === targetVariant) {
    return {
      action: 'skip',
      reason: 'up_to_date',
      targetVariant,
    };
  }

  if (localMeta.variant !== targetVariant) {
    return {
      action: 'download',
      reason: 'variant_changed',
      targetVariant,
    };
  }

  return {
    action: 'download',
    reason: 'version_changed',
    targetVariant,
  };
}

export class MemoryKnowledgeBundleStore implements KnowledgeBundleStore {
  private stored: StoredKnowledgeBundle | null = null;

  async getMeta(): Promise<KnowledgeBundleMeta | null> {
    return this.stored ? { ...this.stored.meta } : null;
  }

  async loadBundle(): Promise<StoredKnowledgeBundle | null> {
    if (!this.stored) {
      return null;
    }
    return {
      meta: { ...this.stored.meta },
      payload: this.stored.payload,
    };
  }

  async saveBundle(payload: KnowledgeBundlePayload, syncedAt: string): Promise<void> {
    this.stored = {
      meta: buildBundleMeta(payload, syncedAt),
      payload,
    };
  }

  async clear(): Promise<void> {
    this.stored = null;
  }
}

export type SyncKnowledgeBundleOptions = {
  store: KnowledgeBundleStore;
  fetchManifest: (options?: { authenticated?: boolean }) => Promise<KnowledgeBundleManifest>;
  downloadBundle: (
    version: string,
    options?: { ifNoneMatch?: string | null; authenticated?: boolean }
  ) => Promise<KnowledgeBundleDownloadResult>;
  now?: () => Date;
};

export async function syncKnowledgeBundle(
  options: SyncKnowledgeBundleOptions
): Promise<BundleSyncResult> {
  const { store, fetchManifest, downloadBundle } = options;
  const now = options.now ?? (() => new Date());

  const localMeta = await store.getMeta();

  let manifest: KnowledgeBundleManifest;
  try {
    manifest = await fetchManifest({ authenticated: true });
  } catch {
    return {
      status: localMeta ? 'offline_cached' : 'unavailable',
      meta: localMeta,
    };
  }

  const decision = decideBundleUpdate(localMeta, manifest);
  if (decision.action === 'skip') {
    return {
      status: 'up_to_date',
      meta: localMeta,
    };
  }

  try {
    const download = await downloadBundle(manifest.version, {
      ifNoneMatch: localMeta?.version ?? null,
      authenticated: true,
    });

    if (download.status === 'not_modified') {
      return {
        status: 'up_to_date',
        meta: localMeta,
      };
    }

    const syncedAt = now().toISOString();
    await store.saveBundle(download.bundle, syncedAt);
    return {
      status: 'updated',
      meta: buildBundleMeta(download.bundle, syncedAt),
    };
  } catch (error) {
    if (error instanceof ApiRequestError && error.status === 403) {
      // Brak dostępu do wariantu pełnego (403): zostaje podstawowy, bez błędu dla użytkownika.
      if (localMeta && localMeta.variant === 'basic') {
        return {
          status: 'kept_basic',
          meta: localMeta,
        };
      }

      try {
        const basicManifest = await fetchManifest({ authenticated: false });
        const basicDownload = await downloadBundle(basicManifest.version, {
          ifNoneMatch: localMeta?.variant === 'basic' ? localMeta.version : null,
          authenticated: false,
        });
        if (basicDownload.status === 'downloaded') {
          const syncedAt = now().toISOString();
          await store.saveBundle(basicDownload.bundle, syncedAt);
          return {
            status: 'fallback_basic',
            meta: buildBundleMeta(basicDownload.bundle, syncedAt),
          };
        }
        return {
          status: 'kept_basic',
          meta: localMeta,
        };
      } catch {
        return {
          status: localMeta ? 'kept_basic' : 'unavailable',
          meta: localMeta,
        };
      }
    }

    return {
      status: localMeta ? 'offline_cached' : 'unavailable',
      meta: localMeta,
    };
  }
}

type SearchableLocalRecord = {
  area: CatalogAreaValue;
  id: string;
  name: string;
  latin: string | null;
  thumb: string | null;
  searchText: string;
  normalizedName: string;
  eans: string[];
};

function collectSearchableRecords(
  bundle: KnowledgeBundlePayload,
  areaFilter?: CatalogAreaValue | null
): SearchableLocalRecord[] {
  const list: SearchableLocalRecord[] = [];

  if (!areaFilter || areaFilter === 'fauna') {
    for (const item of bundle.fauna ?? []) {
      list.push({
        area: 'fauna',
        id: item.id,
        name: item.name,
        latin: item.latin,
        thumb: item.thumb,
        normalizedName: normalizeSearchText(item.name),
        searchText: buildRecordSearchText([item.id, item.name, item.latin, item.kind]),
        eans: extractSpecEans(item.spec),
      });
    }
  }

  if (!areaFilter || areaFilter === 'flora') {
    for (const item of bundle.flora ?? []) {
      list.push({
        area: 'flora',
        id: item.id,
        name: item.name,
        latin: item.latin,
        thumb: item.thumb,
        normalizedName: normalizeSearchText(item.name),
        searchText: buildRecordSearchText([
          item.id,
          item.name,
          item.latin,
          item.plant_zone,
          item.difficulty,
        ]),
        eans: extractSpecEans(item.spec),
      });
    }
  }

  if (!areaFilter || areaFilter === 'equipment') {
    for (const item of bundle.equipment ?? []) {
      list.push({
        area: 'equipment',
        id: item.id,
        name: item.name,
        latin: null,
        thumb: item.thumb,
        normalizedName: normalizeSearchText(item.name),
        searchText: buildRecordSearchText([
          item.id,
          item.name,
          item.category,
          item.kind,
          item.producer,
          item.brand,
        ]),
        eans: extractSpecEans(item.spec),
      });
    }
  }

  if (!areaFilter || areaFilter === 'care') {
    for (const item of bundle.care ?? []) {
      list.push({
        area: 'care',
        id: item.id,
        name: item.name,
        latin: null,
        thumb: item.thumb,
        normalizedName: normalizeSearchText(item.name),
        searchText: buildRecordSearchText([
          item.id,
          item.name,
          item.producer,
          item.brand,
          item.task_category,
          item.task_kind,
          item.domain,
        ]),
        eans: extractSpecEans(item.spec),
      });
    }
  }

  return list;
}

export function searchLocalBundle(
  bundle: KnowledgeBundlePayload | null,
  rawQuery: string,
  options: { area?: CatalogAreaValue | null; limit?: number } = {}
): LocalCatalogSearchResult {
  const minChars = Math.max(1, bundle?.rules?.search_min_chars ?? 2);
  const limit = Math.max(1, Math.min(50, options.limit ?? 30));
  const trimmed = rawQuery.trim();

  if (!bundle || trimmed === '') {
    return {
      hits: [],
      tooShort: false,
      minChars,
      total: 0,
    };
  }

  const normalizedQuery = normalizeSearchText(trimmed);
  const compactDigits = trimmed.replace(/\s+/g, '');
  const isBarcodeQuery = /^\d{8,14}$/.test(compactDigits);

  if (!isBarcodeQuery && normalizedQuery.length < minChars) {
    return {
      hits: [],
      tooShort: true,
      minChars,
      total: 0,
    };
  }

  const queryTokens = normalizedQuery.split(' ').filter((token) => token.length > 0);
  const synonymScores = new Map<string, number>();

  if (bundle.synonyms && normalizedQuery !== '') {
    for (const [alias, targets] of Object.entries(bundle.synonyms)) {
      if (!Array.isArray(targets)) {
        continue;
      }
      const normalizedAlias = normalizeSearchText(alias);
      let aliasScore = 0;
      if (normalizedAlias === normalizedQuery) {
        aliasScore = 96;
      } else if (normalizedQuery.length >= 3 && normalizedAlias.startsWith(normalizedQuery)) {
        aliasScore = 84;
      } else if (normalizedQuery.length >= 3 && normalizedAlias.includes(normalizedQuery)) {
        aliasScore = 76;
      }

      if (aliasScore > 0) {
        for (const target of targets) {
          const key = `${target.area}:${target.id}`;
          const prev = synonymScores.get(key) ?? 0;
          if (aliasScore > prev) {
            synonymScores.set(key, aliasScore);
          }
        }
      }
    }
  }

  const candidates = collectSearchableRecords(bundle, options.area);
  const scored: Array<{ record: SearchableLocalRecord; score: number; matchedByEan: boolean }> = [];

  for (const record of candidates) {
    let score = 0;
    let matchedByEan = false;

    if (record.id.toLowerCase() === normalizedQuery) {
      score = Math.max(score, 100);
    }

    if (isBarcodeQuery && record.eans.includes(compactDigits)) {
      score = Math.max(score, 98);
      matchedByEan = true;
    }

    const synScore = synonymScores.get(`${record.area}:${record.id}`) ?? 0;
    if (synScore > score) {
      score = synScore;
    }

    if (record.normalizedName === normalizedQuery) {
      score = Math.max(score, 95);
    } else if (record.normalizedName.startsWith(normalizedQuery)) {
      score = Math.max(score, 90);
    } else if (record.searchText.includes(normalizedQuery)) {
      score = Math.max(score, 78);
    } else if (
      queryTokens.length > 1 &&
      queryTokens.every((token) => record.searchText.includes(token))
    ) {
      score = Math.max(score, 80);
    }

    if (score > 0) {
      scored.push({ record, score, matchedByEan });
    }
  }

  scored.sort((a, b) => {
    if (b.score !== a.score) {
      return b.score - a.score;
    }
    const nameCmp = a.record.normalizedName.localeCompare(b.record.normalizedName);
    if (nameCmp !== 0) {
      return nameCmp;
    }
    return a.record.id.localeCompare(b.record.id);
  });

  const hits: CatalogSearchHitItem[] = scored.slice(0, limit).map(({ record, matchedByEan }) => ({
    area: record.area,
    id: record.id,
    name: record.name,
    latin_name: record.latin,
    thumbnail_url: record.thumb,
    matched_by_offer_ean: false,
    matched_by_spec_ean: matchedByEan,
    offers_count: 0,
    min_price_grosze: null,
  }));

  return {
    hits,
    tooShort: false,
    minChars,
    total: scored.length,
  };
}

function lookupDictBand(
  bands: KnowledgeBundleDictBand[] | undefined,
  index: number | null | undefined
): KnowledgeBundleDictBand | null {
  if (!bands || typeof index !== 'number') {
    return null;
  }
  return bands.find((band) => band.index === index) ?? bands[index] ?? null;
}

function lookupStringList(list: string[] | undefined, index: number | null | undefined): string | null {
  if (!list || typeof index !== 'number') {
    return null;
  }
  const value = list[index];
  return typeof value === 'string' && value.trim() !== '' ? value.trim() : null;
}

function joinTankBands(
  bands: KnowledgeBundleDictBand[] | undefined,
  indices: number[] | undefined,
  anySize: boolean
): string {
  if (anySize) {
    return 'Wszystkie';
  }
  if (!indices || indices.length === 0) {
    return 'brak danych';
  }
  const labels = indices
    .map((idx) => lookupDictBand(bands, idx)?.label ?? null)
    .filter((label): label is string => Boolean(label));
  return labels.length > 0 ? labels.join(', ') : 'brak danych';
}

function joinTankTypes(
  types: string[] | undefined,
  indices: number[] | undefined,
  anyType: boolean
): string {
  if (anyType) {
    return 'Wszystkie';
  }
  if (!indices || indices.length === 0) {
    return 'brak danych';
  }
  const labels = indices
    .map((idx) => lookupStringList(types, idx))
    .filter((label): label is string => Boolean(label));
  return labels.length > 0 ? labels.join(', ') : 'brak danych';
}

function buildLocalEvidence(
  parameters: Record<string, string>,
  recordId: string,
  batchId: number | null,
  spec: KnowledgeBundleSpec | null
): EvidenceItem[] {
  const evidence: EvidenceItem[] = [];
  for (const [label, value] of Object.entries(parameters)) {
    if (value !== 'brak danych') {
      evidence.push({
        column: label,
        value,
        record_id: recordId,
        batch: batchId,
        source: 'katalog offline',
        text: `${label}: ${value}`,
      });
    }
  }
  if (spec) {
    evidence.push({
      column: 'Specyfikacja',
      value: spec.evidence_quote,
      record_id: recordId,
      batch: batchId,
      source: spec.source_kind_label,
      text: `${spec.source_kind_label}: ${spec.evidence_quote}`,
    });
  }
  return evidence;
}

function buildLocalPhotos(thumb: string | null): CatalogPhotoItem[] {
  if (!thumb || thumb.trim() === '') {
    return [];
  }
  return [
    {
      id: null,
      url: thumb,
      author: null,
      licence: null,
      is_test: false,
      is_shop: false,
      shop_name: null,
    },
  ];
}

function mapLocalFaunaDetail(
  item: KnowledgeBundleFaunaItem,
  bundle: KnowledgeBundlePayload
): CatalogRecordDetail {
  const tempBand = lookupDictBand(bundle.dicts?.temp_bands, item.temp);
  const phLabels = item.unknown_ph
    ? []
    : (item.ph ?? [])
        .map((idx) => lookupDictBand(bundle.dicts?.ph_bands, idx)?.label ?? null)
        .filter((label): label is string => Boolean(label));

  const parameters: Record<string, string> = {
    Rodzaj: displayOrMissing(item.kind),
    Wielkość: displayOrMissing(lookupStringList(bundle.dicts?.fish_bands, item.size)),
    Temperatura: tempBand
      ? tempBand.range_label
        ? `${tempBand.label} (${tempBand.range_label})`
        : tempBand.label
      : 'brak danych',
    pH: phLabels.length > 0 ? phLabels.join(', ') : 'brak danych',
    'Wielkość akwarium': joinTankBands(bundle.dicts?.tank_bands, item.tank_sizes, item.any_size),
    'Typ akwarium': joinTankTypes(bundle.dicts?.tank_types, item.tank_types, item.any_type),
    Temperament: displayOrMissing(lookupStringList(bundle.dicts?.temperaments, item.temperament)),
    Strefa: displayOrMissing(lookupStringList(bundle.dicts?.zones, item.zone)),
  };

  const photos = buildLocalPhotos(item.thumb);
  return {
    area: 'fauna',
    id: item.id,
    name: item.name,
    latin_name: item.latin,
    batch_id: bundle.batch_id,
    description:
      typeof item.description === 'string' && item.description.trim() !== ''
        ? item.description.trim()
        : null,
    parameters,
    photo: photos[0] ?? null,
    photos,
    structured_spec: item.spec,
    evidence: buildLocalEvidence(parameters, item.id, bundle.batch_id, item.spec),
    offers_count: 0,
  };
}

function mapLocalFloraDetail(
  item: KnowledgeBundleFloraItem,
  bundle: KnowledgeBundlePayload
): CatalogRecordDetail {
  const parameters: Record<string, string> = {
    CO2: displayOrMissing(lookupStringList(bundle.dicts?.co2_needs, item.co2)),
    Trudność: displayOrMissing(item.difficulty),
    Strefa: displayOrMissing(item.plant_zone),
    Wielkość: displayOrMissing(item.plant_size),
    'Wielkość akwarium': joinTankBands(bundle.dicts?.tank_bands, item.tank_sizes, item.any_size),
    'Typ akwarium': joinTankTypes(bundle.dicts?.tank_types, item.tank_types, item.any_type),
  };

  const photos = buildLocalPhotos(item.thumb);
  return {
    area: 'flora',
    id: item.id,
    name: item.name,
    latin_name: item.latin,
    batch_id: bundle.batch_id,
    description:
      typeof item.description === 'string' && item.description.trim() !== ''
        ? item.description.trim()
        : null,
    parameters,
    photo: photos[0] ?? null,
    photos,
    structured_spec: item.spec,
    evidence: buildLocalEvidence(parameters, item.id, bundle.batch_id, item.spec),
    offers_count: 0,
  };
}

function mapLocalEquipmentDetail(
  item: KnowledgeBundleEquipmentItem,
  bundle: KnowledgeBundlePayload
): CatalogRecordDetail {
  const parameters: Record<string, string> = {
    Kategoria: displayOrMissing(item.category),
    Rodzaj: displayOrMissing(item.kind),
    Producent: displayOrMissing(item.producer),
    Marka: displayOrMissing(item.brand),
    'Poziom doświadczenia': displayOrMissing(item.level),
    'Wielkość akwarium': joinTankBands(bundle.dicts?.tank_bands, item.tank_sizes, item.any_size),
    'Typ akwarium': joinTankTypes(bundle.dicts?.tank_types, item.tank_types, item.any_type),
  };

  const photos = buildLocalPhotos(item.thumb);
  return {
    area: 'equipment',
    id: item.id,
    name: item.name,
    latin_name: null,
    batch_id: bundle.batch_id,
    description:
      typeof item.description === 'string' && item.description.trim() !== ''
        ? item.description.trim()
        : null,
    parameters,
    photo: photos[0] ?? null,
    photos,
    structured_spec: item.spec,
    evidence: buildLocalEvidence(parameters, item.id, bundle.batch_id, item.spec),
    offers_count: 0,
  };
}

function mapLocalCareDetail(
  item: KnowledgeBundleCareItem,
  bundle: KnowledgeBundlePayload
): CatalogRecordDetail {
  const parameters: Record<string, string> = {
    Producent: displayOrMissing(item.producer),
    Marka: displayOrMissing(item.brand),
    'Kategoria zadania': displayOrMissing(item.task_category),
    'Rodzaj zadania': displayOrMissing(item.task_kind),
    Obszar: displayOrMissing(item.domain),
  };

  const photos = buildLocalPhotos(item.thumb);
  return {
    area: 'care',
    id: item.id,
    name: item.name,
    latin_name: null,
    batch_id: bundle.batch_id,
    description:
      typeof item.description === 'string' && item.description.trim() !== ''
        ? item.description.trim()
        : null,
    parameters,
    photo: photos[0] ?? null,
    photos,
    structured_spec: item.spec,
    evidence: buildLocalEvidence(parameters, item.id, bundle.batch_id, item.spec),
    offers_count: 0,
  };
}

export function findLocalCatalogRecord(
  bundle: KnowledgeBundlePayload | null,
  area: string,
  id: string
): CatalogRecordDetail | null {
  if (!bundle) {
    return null;
  }
  const normalizedArea = area.trim().toLowerCase();
  const normalizedId = id.trim().toUpperCase();

  if (normalizedArea === 'fauna') {
    const found = (bundle.fauna ?? []).find((item) => item.id.toUpperCase() === normalizedId);
    return found ? mapLocalFaunaDetail(found, bundle) : null;
  }
  if (normalizedArea === 'flora') {
    const found = (bundle.flora ?? []).find((item) => item.id.toUpperCase() === normalizedId);
    return found ? mapLocalFloraDetail(found, bundle) : null;
  }
  if (normalizedArea === 'equipment') {
    const found = (bundle.equipment ?? []).find((item) => item.id.toUpperCase() === normalizedId);
    return found ? mapLocalEquipmentDetail(found, bundle) : null;
  }
  if (normalizedArea === 'care') {
    const found = (bundle.care ?? []).find((item) => item.id.toUpperCase() === normalizedId);
    return found ? mapLocalCareDetail(found, bundle) : null;
  }

  return null;
}
