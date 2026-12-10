import {
  ApiRequestError,
  createApiClient,
  type KnowledgeBundleManifest,
  type KnowledgeBundlePayload,
  type ResponseLike,
} from '@/lib/api';
import {
  decideBundleUpdate,
  findLocalCatalogRecord,
  foldPolish,
  MemoryKnowledgeBundleStore,
  searchLocalBundle,
  syncKnowledgeBundle,
} from '@/lib/knowledgeBundle';

function makeResponse(
  status: number,
  body: unknown,
  headersMap: Record<string, string> = {}
): ResponseLike {
  const normalized: Record<string, string> = {};
  for (const [k, v] of Object.entries(headersMap)) {
    normalized[k.toLowerCase()] = v;
  }
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: {
      get: (name: string) => normalized[name.toLowerCase()] ?? null,
    },
    async text() {
      return typeof body === 'string' ? body : JSON.stringify(body);
    },
  };
}

function makeSampleBundle(
  overrides: Partial<KnowledgeBundlePayload> = {}
): KnowledgeBundlePayload {
  const variant = overrides.variant ?? 'basic';
  return {
    version: overrides.version ?? (variant === 'full' ? '4-full12345678' : '4-basic1234567'),
    sha256: overrides.sha256 ?? 'abc123def456',
    generated_at: overrides.generated_at ?? '2026-12-10T08:00:00Z',
    variant,
    batch_id: overrides.batch_id ?? 4,
    dicts: {
      tank_bands: [
        { code: 'nano', index: 0, label: 'Nano (< 40 l)', volume: '< 40 l' },
        { code: 'small', index: 1, label: 'Małe (40-100 l)', volume: '40-100 l' },
        { code: 'medium', index: 2, label: 'Średnie (101-250 l)', volume: '101-250 l' },
      ],
      fish_bands: ['Mała (< 5 cm)', 'Średnia (5-10 cm)'],
      temp_bands: [
        { code: 'cold', index: 0, label: 'Zimna', range_label: '18-21,5 °C' },
        { code: 'temperate', index: 1, label: 'Umiarkowana', range_label: '22-25,5 °C' },
        { code: 'warm', index: 2, label: 'Ciepła', range_label: '26-30 °C' },
      ],
      ph_bands: [
        { code: 'acidic', index: 0, label: 'Kwaśna' },
        { code: 'neutral', index: 1, label: 'Obojętna' },
      ],
      temperaments: ['Spokojna', 'Terytorialna'],
      zones: ['Środkowa', 'Dolna'],
      co2_needs: ['Bez CO2', 'Zalecane CO2'],
      tank_types: ['Ogólne / Towarzyskie', 'Roślinne'],
    },
    rules: {
      fit_thresholds: [50, 70, 85],
      search_min_chars: 2,
      compat_severity: {},
      compat_checks: ['tank_too_small', 'temperature_pair'],
    },
    fauna: [
      {
        id: 'FN0011',
        name: 'Neon Innesa',
        latin: 'Paracheirodon innesi',
        kind: 'Ryba',
        size: 0,
        temp: 0,
        ph: [0],
        tank_sizes: [1, 2],
        tank_types: [0, 1],
        temperament: 0,
        zone: 0,
        any_size: false,
        any_type: false,
        unknown_ph: false,
        thumb: '/storage/photos/neon.jpg',
        spec: null,
        ...(variant === 'full' ? { description: 'Spokojna ryba ławicowa z Ameryki Południowej.' } : {}),
      },
      {
        id: 'FN0090',
        name: 'Bojownik Syjamski',
        latin: 'Betta splendens',
        kind: 'Ryba',
        size: 1,
        temp: 2,
        ph: [1],
        tank_sizes: [0, 1],
        tank_types: [0],
        temperament: 1,
        zone: null,
        any_size: false,
        any_type: false,
        unknown_ph: false,
        thumb: null,
        spec: null,
      },
    ],
    flora: [
      {
        id: 'FL0005',
        name: 'Anubias karłowaty',
        latin: 'Anubias barteri var. nana',
        co2: 0,
        tank_sizes: [],
        tank_types: [0, 1],
        any_size: true,
        any_type: false,
        difficulty: 'Łatwa',
        plant_zone: 'Pierwszy plan',
        plant_size: 'Mała',
        thumb: null,
        spec: null,
      },
    ],
    equipment: [
      {
        id: 'EQ0012',
        name: 'Grzałka z termostatem 100W',
        category: 'Ogrzewanie',
        kind: 'Grzałka',
        producer: 'Aquael',
        brand: 'Ultra Heater',
        level: 'Początkujący',
        tank_sizes: [1, 2],
        tank_types: [],
        any_size: false,
        any_type: true,
        thumb: null,
        spec: null,
      },
    ],
    care: [
      {
        id: 'CH0048',
        name: 'Seachem Prime',
        producer: 'Seachem',
        brand: 'Prime',
        task_category: 'Uzdatnianie wody',
        task_kind: 'Uzdatniacz',
        domain: 'Woda',
        thumb: null,
        spec: {
          ean: '0000116043304',
          source_kind: 'manufacturer_label',
          source_kind_label: 'Etykieta producenta',
          source_ref: 'Etykieta Seachem Prime',
          evidence_quote: '5 ml na każde 200 l nowej wody.',
          attributes: {
            dose_amount: 5,
            dose_unit: 'ml',
            dose_per_liters: 200,
            packages: [{ ean: '4004218294561', package_amount: 250, unit: 'ml' }],
          },
          verified_at: '2026-12-10T07:00:00Z',
        },
      },
    ],
    synonyms: {
      'neonki innesa': [{ area: 'fauna', id: 'FN0011', name: 'Neon Innesa' }],
      'paracheirodon innesi': [{ area: 'fauna', id: 'FN0011', name: 'Neon Innesa' }],
      'bojownik syjamski': [{ area: 'fauna', id: 'FN0090', name: 'Bojownik Syjamski' }],
    },
    ...overrides,
  };
}

function makeManifest(
  variant: 'basic' | 'full',
  version: string,
  batchId = 4
): KnowledgeBundleManifest {
  return {
    version,
    variant,
    batch_id: batchId,
    size_bytes: variant === 'full' ? 850000 : 180000,
    sha256: 'abc123def456',
    generated_at: '2026-12-10T08:00:00Z',
    url: `/api/v1/kb/bundle/${version}`,
  };
}

describe('porównanie wersji paczki wiedzy i wybór wariantu', () => {
  it('podejmuje właściwą decyzję o pobraniu lub pominięciu paczki', () => {
    expect(
      decideBundleUpdate(null, { version: '4-basic1234567', variant: 'basic' })
    ).toEqual({
      action: 'download',
      reason: 'missing',
      targetVariant: 'basic',
    });

    const localBasic = {
      version: '4-basic1234567',
      variant: 'basic' as const,
      batchId: 4,
      sha256: 'abc',
      generatedAt: '2026-12-10T08:00:00Z',
      syncedAt: '2026-12-10T08:05:00Z',
    };

    expect(
      decideBundleUpdate(localBasic, { version: '4-basic1234567', variant: 'basic' })
    ).toEqual({
      action: 'skip',
      reason: 'up_to_date',
      targetVariant: 'basic',
    });

    expect(
      decideBundleUpdate(localBasic, { version: '5-basic9999999', variant: 'basic' })
    ).toEqual({
      action: 'download',
      reason: 'version_changed',
      targetVariant: 'basic',
    });

    expect(
      decideBundleUpdate(localBasic, { version: '4-full12345678', variant: 'full' })
    ).toEqual({
      action: 'download',
      reason: 'variant_changed',
      targetVariant: 'full',
    });
  });

  it('pobiera paczkę przy pierwszym starcie, pomija przy zgodnej wersji i aktualizuje po zmianie', async () => {
    const store = new MemoryKnowledgeBundleStore();
    const basicV1 = makeSampleBundle({ version: '4-basic1111111', variant: 'basic' });
    const basicV2 = makeSampleBundle({ version: '5-basic2222222', variant: 'basic', batch_id: 5 });

    const manifests = [
      makeManifest('basic', basicV1.version, 4),
      makeManifest('basic', basicV1.version, 4),
      makeManifest('basic', basicV2.version, 5),
    ];
    let manifestIdx = 0;
    const fetchManifest = jest.fn(async (_opts?: { authenticated?: boolean }) => {
      const next = manifests[manifestIdx] ?? manifests[manifests.length - 1];
      manifestIdx += 1;
      return next;
    });

    const downloads = [
      { status: 'downloaded' as const, bundle: basicV1 },
      { status: 'downloaded' as const, bundle: basicV2 },
    ];
    let downloadIdx = 0;
    const downloadBundle = jest.fn(
      async (
        _version: string,
        _opts?: { ifNoneMatch?: string | null; authenticated?: boolean }
      ) => {
        const next = downloads[downloadIdx] ?? downloads[downloads.length - 1];
        downloadIdx += 1;
        return next;
      }
    );

    const first = await syncKnowledgeBundle({
      store,
      fetchManifest,
      downloadBundle,
      now: () => new Date('2026-12-10T08:10:00Z'),
    });
    expect(first.status).toBe('updated');
    expect(first.meta?.version).toBe('4-basic1111111');
    expect(first.meta?.variant).toBe('basic');

    // Drugi raz: ta sama wersja -> brak pobierania.
    const second = await syncKnowledgeBundle({ store, fetchManifest, downloadBundle });
    expect(second.status).toBe('up_to_date');
    expect(downloadBundle).toHaveBeenCalledTimes(1);

    // Trzeci raz: nowa wersja -> pobiera i zapisuje z If-None-Match.
    const third = await syncKnowledgeBundle({ store, fetchManifest, downloadBundle });
    expect(third.status).toBe('updated');
    expect(third.meta?.version).toBe('5-basic2222222');
    expect(downloadBundle).toHaveBeenLastCalledWith('5-basic2222222', {
      ifNoneMatch: '4-basic1111111',
      authenticated: true,
    });
  });

  it('po 403 dla wariantu pełnego zostawia wariant podstawowy bez błędu dla użytkownika', async () => {
    const store = new MemoryKnowledgeBundleStore();
    const basicBundle = makeSampleBundle({ version: '4-basic1111111', variant: 'basic' });
    await store.saveBundle(basicBundle, '2026-12-10T08:00:00Z');

    const result = await syncKnowledgeBundle({
      store,
      fetchManifest: async () => makeManifest('full', '4-full99999999'),
      downloadBundle: async () => {
        throw new ApiRequestError(
          403,
          'fishroom_required',
          'Pełna paczka bazy wiedzy jest dostępna w planie Pro.'
        );
      },
    });

    expect(result.status).toBe('kept_basic');
    expect(result.meta?.variant).toBe('basic');
    expect(result.meta?.version).toBe('4-basic1111111');
    expect((await store.loadBundle())?.meta.variant).toBe('basic');
  });

  it('po 403 bez lokalnej paczki pobiera wariant podstawowy jako fallback bez błędu', async () => {
    const store = new MemoryKnowledgeBundleStore();
    const basicBundle = makeSampleBundle({ version: '4-basic1111111', variant: 'basic' });

    const fetchManifest = jest.fn(async (opts?: { authenticated?: boolean }) =>
      opts?.authenticated === false
        ? makeManifest('basic', basicBundle.version)
        : makeManifest('full', '4-full99999999')
    );

    const downloadBundle = jest.fn(
      async (
        _version: string,
        opts?: { ifNoneMatch?: string | null; authenticated?: boolean }
      ) => {
        if (opts?.authenticated !== false) {
          throw new ApiRequestError(403, 'fishroom_required', 'Wymagany plan Pro.');
        }
        return { status: 'downloaded' as const, bundle: basicBundle };
      }
    );

    const result = await syncKnowledgeBundle({ store, fetchManifest, downloadBundle });

    expect(result.status).toBe('fallback_basic');
    expect(result.meta?.variant).toBe('basic');
    expect(result.meta?.version).toBe('4-basic1111111');
  });

  it('działa bez sieci po pierwszym pobraniu i obsługuje 304 Not Modified w kliencie API', async () => {
    const store = new MemoryKnowledgeBundleStore();
    const fullBundle = makeSampleBundle({ version: '4-full12345678', variant: 'full' });
    await store.saveBundle(fullBundle, '2026-12-10T08:00:00Z');

    const offlineDownload = jest.fn(
      async (
        _version: string,
        _opts?: { ifNoneMatch?: string | null; authenticated?: boolean }
      ) => ({ status: 'not_modified' as const })
    );
    const offlineResult = await syncKnowledgeBundle({
      store,
      fetchManifest: async () => {
        throw new ApiRequestError(0, 'network_error', 'Brak połączenia');
      },
      downloadBundle: offlineDownload,
    });

    expect(offlineResult.status).toBe('offline_cached');
    expect(offlineResult.meta?.version).toBe('4-full12345678');
    expect(offlineDownload).not.toHaveBeenCalled();

    const fetchMock = jest.fn(async () => makeResponse(304, '', { ETag: '"4-full12345678"' }));
    const client = createApiClient({
      baseUrl: 'http://localhost:8000',
      fetchImpl: fetchMock,
    });

    const downloadResult = await client.downloadKnowledgeBundle('4-full12345678', {
      ifNoneMatch: '4-full12345678',
    });
    expect(downloadResult).toEqual({ status: 'not_modified' });
    expect(fetchMock).toHaveBeenCalledWith(
      'http://localhost:8000/api/v1/kb/bundle/4-full12345678',
      expect.objectContaining({
        headers: expect.objectContaining({
          'If-None-Match': '"4-full12345678"',
        }),
      })
    );
  });
});

describe('wyszukiwanie lokalne w paczce offline i karta rekordu', () => {
  const basicBundle = makeSampleBundle({ variant: 'basic' });
  const fullBundle = makeSampleBundle({ variant: 'full' });

  it('normalizuje polskie znaki diakrytyczne zgodnie z Catalog::fold', () => {
    expect(foldPolish('Żółta Łąka Roślinna Ślimak')).toBe('zolta laka roslinna slimak');
  });

  it('wyszukuje po nazwie polskiej, łacińskiej, synonimie, ID i kodzie EAN', () => {
    const bySynonym = searchLocalBundle(basicBundle, 'neonki innesa');
    expect(bySynonym.tooShort).toBe(false);
    expect(bySynonym.hits.map((h) => h.id)).toContain('FN0011');

    const byLatin = searchLocalBundle(basicBundle, 'Paracheirodon innesi');
    expect(byLatin.hits[0]?.id).toBe('FN0011');

    const byPolishWithoutDiacritics = searchLocalBundle(basicBundle, 'grzalka');
    expect(byPolishWithoutDiacritics.hits.map((h) => h.id)).toContain('EQ0012');

    const byId = searchLocalBundle(basicBundle, 'ch0048');
    expect(byId.hits[0]?.id).toBe('CH0048');

    const byMainEan = searchLocalBundle(basicBundle, '0000116043304');
    expect(byMainEan.hits[0]?.id).toBe('CH0048');
    expect(byMainEan.hits[0]?.matched_by_spec_ean).toBe(true);

    const byPackageEan = searchLocalBundle(basicBundle, '4004218294561');
    expect(byPackageEan.hits[0]?.id).toBe('CH0048');
  });

  it('filtruje wyniki po obszarze i pilnuje minimalnej długości frazy', () => {
    const floraOnly = searchLocalBundle(basicBundle, 'anubias', { area: 'flora' });
    expect(floraOnly.hits).toHaveLength(1);
    expect(floraOnly.hits[0]?.id).toBe('FL0005');

    const wrongArea = searchLocalBundle(basicBundle, 'anubias', { area: 'fauna' });
    expect(wrongArea.hits).toHaveLength(0);

    const tooShort = searchLocalBundle(basicBundle, 'a');
    expect(tooShort.tooShort).toBe(true);
    expect(tooShort.hits).toEqual([]);
  });

  it('buduje lokalną kartę rekordu z parametrami, dowodem i brakiem danych', () => {
    const neonBasic = findLocalCatalogRecord(basicBundle, 'fauna', 'FN0011');
    expect(neonBasic).not.toBeNull();
    expect(neonBasic?.description).toBeNull();
    expect(neonBasic?.parameters['Temperatura']).toBe('Zimna (18-21,5 °C)');
    expect(neonBasic?.parameters['pH']).toBe('Kwaśna');
    expect(neonBasic?.evidence.length).toBeGreaterThan(0);

    const neonFull = findLocalCatalogRecord(fullBundle, 'fauna', 'FN0011');
    expect(neonFull?.description).toBe('Spokojna ryba ławicowa z Ameryki Południowej.');

    const betta = findLocalCatalogRecord(basicBundle, 'fauna', 'FN0090');
    expect(betta?.parameters['Strefa']).toBe('brak danych');

    const prime = findLocalCatalogRecord(basicBundle, 'care', 'CH0048');
    expect(prime?.structured_spec?.ean).toBe('0000116043304');
    expect(prime?.evidence.some((e) => e.column === 'Specyfikacja')).toBe(true);
  });
});
