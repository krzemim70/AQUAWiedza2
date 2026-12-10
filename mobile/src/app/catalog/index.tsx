import { useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup } from '@/components/aquarium';
import { Banner, PrimaryButton, SecondaryButton, TextField } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type CatalogAreaValue,
  type CatalogSearchHitItem,
} from '@/lib/api';
import {
  mapBundleVariantLabel,
  mapCatalogAreaLabel,
  searchLocalBundle,
} from '@/lib/knowledgeBundle';
import { displayOrMissing } from '@/lib/plan';
import { formatPriceGroszePl } from '@/lib/supplies';
import { useSession } from '@/state/session';

type AreaFilterValue = 'all' | 'fauna' | 'flora' | 'equipment' | 'care';

const AREA_FILTER_OPTIONS: readonly { value: AreaFilterValue; label: string }[] = [
  { value: 'all', label: 'Wszystkie' },
  { value: 'fauna', label: 'Fauna' },
  { value: 'flora', label: 'Rośliny' },
  { value: 'equipment', label: 'Sprzęt' },
  { value: 'care', label: 'Pielęgnacja' },
] as const;

function readSingleParam(value?: string | string[]): string {
  const single = Array.isArray(value) ? value[0] : value;
  return typeof single === 'string' ? single.trim() : '';
}

function parseAreaFilter(raw: string): AreaFilterValue {
  if (raw === 'fauna' || raw === 'flora' || raw === 'equipment' || raw === 'care') {
    return raw;
  }
  return 'all';
}

export default function CatalogSearchScreen() {
  const router = useRouter();
  const routeParams = useLocalSearchParams<{
    q?: string | string[];
    area?: string | string[];
  }>();

  const initialQuery = readSingleParam(routeParams.q);
  const initialArea = parseAreaFilter(readSingleParam(routeParams.area));

  const { api, kbBundle, kbSyncing, syncKnowledgeBundle } = useSession();

  const [query, setQuery] = useState(initialQuery);
  const [areaFilter, setAreaFilter] = useState<AreaFilterValue>(initialArea);
  const [onlineHits, setOnlineHits] = useState<CatalogSearchHitItem[] | null>(null);
  const [onlineLoading, setOnlineLoading] = useState(false);
  const [offlineFallbackNotice, setOfflineFallbackNotice] = useState<string | null>(null);
  const [onlineError, setOnlineError] = useState<string | null>(null);
  const requestSeqRef = useRef(0);

  const selectedArea: CatalogAreaValue | null = areaFilter === 'all' ? null : areaFilter;

  const localResult = useMemo(
    () =>
      searchLocalBundle(kbBundle?.payload ?? null, query, {
        area: selectedArea,
        limit: 30,
      }),
    [kbBundle, query, selectedArea]
  );

  const browseRecords = useMemo<CatalogSearchHitItem[]>(() => {
    if (!kbBundle || query.trim() !== '') {
      return [];
    }
    const payload = kbBundle.payload;
    const list: CatalogSearchHitItem[] = [];
    const pushItem = (
      area: CatalogAreaValue,
      id: string,
      name: string,
      latin: string | null,
      thumb: string | null
    ) => {
      list.push({
        area,
        id,
        name,
        latin_name: latin,
        thumbnail_url: thumb,
        matched_by_offer_ean: false,
        matched_by_spec_ean: false,
        offers_count: 0,
        min_price_grosze: null,
      });
    };

    if (!selectedArea || selectedArea === 'fauna') {
      for (const item of payload.fauna.slice(0, 15)) {
        pushItem('fauna', item.id, item.name, item.latin, item.thumb);
      }
    }
    if (!selectedArea || selectedArea === 'flora') {
      for (const item of payload.flora.slice(0, 15)) {
        pushItem('flora', item.id, item.name, item.latin, item.thumb);
      }
    }
    if (!selectedArea || selectedArea === 'equipment') {
      for (const item of payload.equipment.slice(0, 15)) {
        pushItem('equipment', item.id, item.name, null, item.thumb);
      }
    }
    if (!selectedArea || selectedArea === 'care') {
      for (const item of payload.care.slice(0, 15)) {
        pushItem('care', item.id, item.name, null, item.thumb);
      }
    }
    return list.slice(0, 25);
  }, [kbBundle, query, selectedArea]);

  const runOnlineSearch = useCallback(
    async (rawText: string, area: CatalogAreaValue | null) => {
      const trimmed = rawText.trim();
      const minChars = kbBundle?.payload.rules?.search_min_chars ?? 2;
      if (trimmed.length < minChars) {
        setOnlineHits(null);
        setOfflineFallbackNotice(null);
        setOnlineError(null);
        setOnlineLoading(false);
        return;
      }

      const seq = requestSeqRef.current + 1;
      requestSeqRef.current = seq;
      setOnlineLoading(true);
      setOnlineError(null);
      setOfflineFallbackNotice(null);

      try {
        const response = await api.searchCatalog(trimmed, { area, limit: 30 });
        if (requestSeqRef.current !== seq) {
          return;
        }
        setOnlineHits(response.data);
      } catch (error) {
        if (requestSeqRef.current !== seq) {
          return;
        }
        setOnlineHits(null);
        if (kbBundle) {
          setOfflineFallbackNotice('Tryb offline: wyświetlane są wyniki z lokalnej paczki wiedzy.');
        } else if (error instanceof ApiRequestError) {
          if (error.status !== 401 && error.code !== 'consents_required') {
            setOnlineError(error.message);
          }
        } else {
          setOnlineError('Brak połączenia');
        }
      } finally {
        if (requestSeqRef.current === seq) {
          setOnlineLoading(false);
        }
      }
    },
    [api, kbBundle]
  );

  useEffect(() => {
    const trimmed = query.trim();
    if (trimmed === '') {
      setOnlineHits(null);
      setOfflineFallbackNotice(null);
      setOnlineError(null);
      setOnlineLoading(false);
      return;
    }

    const timer = setTimeout(() => {
      void runOnlineSearch(trimmed, selectedArea);
    }, 300);

    return () => {
      clearTimeout(timer);
    };
  }, [query, selectedArea, runOnlineSearch]);

  const trimmedQuery = query.trim();
  const showingBrowse = trimmedQuery === '';
  const displayedHits: CatalogSearchHitItem[] = showingBrowse
    ? browseRecords
    : onlineHits !== null
      ? onlineHits
      : localResult.hits;

  const sourceLabel = showingBrowse
    ? 'Lokalna paczka wiedzy'
    : onlineHits !== null
      ? 'Wyniki z API katalogu'
      : kbBundle
        ? 'Wyniki z lokalnej paczki offline'
        : null;

  return (
    <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
      <View style={styles.container}>
        <View style={styles.card}>
          <TextField
            label="Szukaj gatunków, roślin i produktów"
            value={query}
            onChangeText={setQuery}
            placeholder="np. Neon Innesa, Paracheirodon, grzałka, Prime"
            hint="Działa najpierw z lokalnej paczki offline, a z siecią uzupełnia wyniki przez API."
            returnKeyType="search"
            onSubmitEditing={() => {
              void runOnlineSearch(query, selectedArea);
            }}
          />

          <ChoiceChipGroup
            options={AREA_FILTER_OPTIONS}
            selected={areaFilter}
            onSelect={setAreaFilter}
          />

          <PrimaryButton
            label="Szukaj"
            loading={onlineLoading}
            onPress={() => {
              void runOnlineSearch(query, selectedArea);
            }}
          />
        </View>

        <View style={styles.bundleStatusRow}>
          <View style={styles.bundleStatusTextCol}>
            <Text style={styles.bundleStatusText}>
              {kbBundle
                ? `Paczka offline: ${mapBundleVariantLabel(kbBundle.meta.variant)} (wersja ${kbBundle.meta.version})`
                : kbSyncing
                  ? 'Pobieranie paczki wiedzy offline…'
                  : 'Paczka offline: brak danych lokalnych'}
            </Text>
          </View>
          {!kbSyncing ? (
            <Pressable
              accessibilityRole="button"
              onPress={() => {
                void syncKnowledgeBundle();
              }}
              style={({ pressed }) => [styles.syncChip, pressed && styles.pressed]}>
              <Text style={styles.syncChipText}>Odśwież</Text>
            </Pressable>
          ) : (
            <ActivityIndicator size="small" color={Colors.accent} />
          )}
        </View>

        {offlineFallbackNotice ? <Banner variant="info" message={offlineFallbackNotice} /> : null}
        {onlineError ? <Banner variant="error" message={onlineError} /> : null}

        {!showingBrowse && localResult.tooShort ? (
          <Banner
            variant="info"
            message={`Wpisz co najmniej ${localResult.minChars} znaki, aby wyszukać w katalogu.`}
          />
        ) : null}

        {sourceLabel && displayedHits.length > 0 ? (
          <Text style={styles.resultsHeader}>
            {showingBrowse
              ? `Podgląd lokalnej paczki (${displayedHits.length})`
              : `${sourceLabel} (${displayedHits.length})`}
          </Text>
        ) : null}

        {!showingBrowse && !localResult.tooShort && !onlineLoading && displayedHits.length === 0 ? (
          <View style={styles.card}>
            <Text style={styles.emptyTitle}>Brak wyników</Text>
            <Text style={styles.mutedText}>
              Nie znaleziono pasujących rekordów w bazie wiedzy dla frazy „{trimmedQuery}”.
            </Text>
            {areaFilter !== 'all' ? (
              <SecondaryButton
                label="Szukaj we wszystkich obszarach"
                onPress={() => setAreaFilter('all')}
              />
            ) : null}
          </View>
        ) : null}

        {displayedHits.map((hit) => (
          <Pressable
            key={`${hit.area}-${hit.id}`}
            accessibilityRole="button"
            accessibilityLabel={`Otwórz kartę ${hit.name}`}
            onPress={() =>
              router.push({
                pathname: '/catalog/[area]/[id]',
                params: { area: String(hit.area), id: hit.id },
              } as Href)
            }
            style={({ pressed }) => [styles.hitCard, pressed && styles.hitCardPressed]}>
            <View style={styles.hitHeader}>
              <Text style={styles.hitName}>{displayOrMissing(hit.name)}</Text>
              <View style={styles.areaBadge}>
                <Text style={styles.areaBadgeText}>{mapCatalogAreaLabel(hit.area)}</Text>
              </View>
            </View>

            {hit.latin_name ? <Text style={styles.hitLatin}>{hit.latin_name}</Text> : null}

            <View style={styles.hitMetaRow}>
              <Text style={styles.hitMeta}>ID: {hit.id}</Text>
              {hit.offers_count > 0 ? (
                <Text style={styles.hitPrice}>
                  Oferty: {hit.offers_count}
                  {hit.min_price_grosze !== null
                    ? ` (od ${formatPriceGroszePl(hit.min_price_grosze)})`
                    : ''}
                </Text>
              ) : null}
            </View>
          </Pressable>
        ))}
      </View>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  content: {
    flexGrow: 1,
    padding: Spacing.lg,
    paddingBottom: Spacing.xxl,
  },
  container: {
    width: '100%',
    maxWidth: 640,
    alignSelf: 'center',
    gap: Spacing.md,
  },
  card: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  bundleStatusRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
  },
  bundleStatusTextCol: {
    flex: 1,
  },
  bundleStatusText: {
    color: Colors.textMuted,
    fontSize: 12,
    lineHeight: 16,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  syncChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.sm,
  },
  syncChipText: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  resultsHeader: {
    color: Colors.textMuted,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  emptyTitle: {
    color: Colors.text,
    fontSize: 17,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  hitCard: {
    minHeight: TouchTarget.min,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  hitCardPressed: {
    backgroundColor: Colors.surfaceSubtle,
  },
  hitHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  hitName: {
    flex: 1,
    color: Colors.text,
    fontSize: 16,
    lineHeight: 22,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  areaBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 2,
    paddingHorizontal: Spacing.sm,
  },
  areaBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  hitLatin: {
    color: Colors.textMuted,
    fontSize: 13,
    fontStyle: 'italic',
    fontFamily: FontFamily,
  },
  hitMetaRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: Spacing.sm,
    marginTop: 2,
  },
  hitMeta: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  hitPrice: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
