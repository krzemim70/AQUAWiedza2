import { Image } from 'expo-image';
import { Stack, useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { EvidenceDisclosure } from '@/components/aquarium';
import {
  Banner,
  DestructiveButton,
  PrimaryButton,
  SecondaryButton,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import {
  ApiRequestError,
  getOfferWebUrl,
  type CatalogRecordDetail,
  type WatchesListMeta,
} from '@/lib/api';
import {
  findLocalCatalogRecord,
  mapCatalogAreaLabel,
} from '@/lib/knowledgeBundle';
import { displayOrMissing } from '@/lib/plan';
import { useSession } from '@/state/session';

function readSingleParam(value?: string | string[]): string {
  const single = Array.isArray(value) ? value[0] : value;
  return typeof single === 'string' ? single.trim() : '';
}

export default function CatalogRecordDetailScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{
    area?: string | string[];
    id?: string | string[];
  }>();
  const area = readSingleParam(params.area).toLowerCase();
  const recordId = readSingleParam(params.id).toUpperCase();

  const { api, kbBundle, isAuthenticated, isGuest } = useSession();

  const localRecord = useMemo(
    () => findLocalCatalogRecord(kbBundle?.payload ?? null, area, recordId),
    [kbBundle, area, recordId]
  );

  const [remoteRecord, setRemoteRecord] = useState<CatalogRecordDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [offlineNotice, setOfflineNotice] = useState<string | null>(null);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const [isWatched, setIsWatched] = useState(false);
  const [watchMeta, setWatchMeta] = useState<WatchesListMeta | null>(null);
  const [watchBusy, setWatchBusy] = useState(false);
  const [watchNotice, setWatchNotice] = useState<{
    variant: 'success' | 'error' | 'info';
    message: string;
  } | null>(null);

  useEffect(() => {
    if (!isAuthenticated || !area || !recordId) {
      setIsWatched(false);
      setWatchMeta(null);
      return;
    }
    let cancelled = false;
    void (async () => {
      try {
        const response = await api.getWatches();
        if (!cancelled) {
          setWatchMeta(response.meta);
          const found = response.data.some(
            (item) =>
              item.area.toLowerCase() === area &&
              item.legacy_id.toUpperCase() === recordId &&
              item.status === 'pending'
          );
          setIsWatched(found);
        }
      } catch {
        // Brak dostępu do obserwacji offline nie blokuje podglądu karty.
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [api, isAuthenticated, area, recordId]);

  async function handleToggleWatch() {
    if (!area || !recordId) {
      return;
    }
    setWatchNotice(null);
    setWatchBusy(true);
    try {
      if (isWatched) {
        await api.removeWatchByRecord(area, recordId);
        setIsWatched(false);
        setWatchMeta((prev) =>
          prev
            ? {
                ...prev,
                pending_count: Math.max(0, prev.pending_count - 1),
                can_add: Math.max(0, prev.pending_count - 1) < prev.limit,
              }
            : prev
        );
        setWatchNotice({
          variant: 'info',
          message: 'Usunięto rekord z obserwowanych.',
        });
      } else {
        await api.addWatch(area, recordId);
        setIsWatched(true);
        setWatchMeta((prev) =>
          prev
            ? {
                ...prev,
                pending_count: prev.pending_count + 1,
                can_add: prev.pending_count + 1 < prev.limit,
              }
            : prev
        );
        setWatchNotice({
          variant: 'success',
          message: 'Dodano do obserwowanych. Damy znać, gdy pojawi się oferta.',
        });
      }
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          const firstField = Object.values(error.fieldErrors)[0]?.[0];
          setWatchNotice({
            variant: 'error',
            message: firstField ?? error.message,
          });
        }
      } else {
        setWatchNotice({ variant: 'error', message: 'Brak połączenia' });
      }
    } finally {
      setWatchBusy(false);
    }
  }

  useEffect(() => {
    if (!area || !recordId) {
      setLoading(false);
      setErrorMessage('Nieprawidłowy adres rekordu katalogu.');
      return;
    }

    let cancelled = false;
    setLoading(true);
    setErrorMessage(null);
    setOfflineNotice(null);

    void (async () => {
      try {
        const fetched = await api.getCatalogRecord(area, recordId);
        if (!cancelled) {
          setRemoteRecord(fetched);
        }
      } catch (error) {
        if (cancelled) {
          return;
        }
        if (localRecord) {
          setOfflineNotice('Podgląd offline z lokalnej paczki wiedzy.');
        } else if (error instanceof ApiRequestError) {
          if (error.status !== 401 && error.code !== 'consents_required') {
            setErrorMessage(error.message);
          }
        } else {
          setErrorMessage('Brak połączenia i brak tego rekordu w lokalnej paczce wiedzy.');
        }
      } finally {
        if (!cancelled) {
          setLoading(false);
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [api, area, recordId, localRecord]);

  const record = remoteRecord ?? localRecord;
  const parameterEntries = record ? Object.entries(record.parameters ?? {}) : [];
  const photoUrl = record?.photo?.url ? getOfferWebUrl(record.photo.url) : null;
  const canCheckInAdvisor = record?.area === 'fauna' || record?.area === 'flora';

  return (
    <>
      <Stack.Screen options={{ title: record?.name ?? 'Karta rekordu' }} />
      <ScrollView contentContainerStyle={styles.content}>
        <View style={styles.container}>
          {offlineNotice ? <Banner variant="info" message={offlineNotice} /> : null}
          {errorMessage ? <Banner variant="error" message={errorMessage} /> : null}

          {loading && !record ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wczytywanie karty rekordu…</Text>
            </View>
          ) : null}

          {record ? (
            <>
              <View style={styles.card}>
                <View style={styles.headerRow}>
                  <View style={styles.headerMain}>
                    <Text style={styles.recordTitle}>{displayOrMissing(record.name)}</Text>
                    {record.latin_name ? (
                      <Text style={styles.latinName}>{record.latin_name}</Text>
                    ) : null}
                  </View>
                  <View style={styles.areaBadge}>
                    <Text style={styles.areaBadgeText}>{mapCatalogAreaLabel(record.area)}</Text>
                  </View>
                </View>

                <Text style={styles.metaText}>
                  ID: {record.id} | Partia:{' '}
                  {record.batch_id !== null && record.batch_id !== undefined
                    ? String(record.batch_id)
                    : 'brak danych'}
                </Text>

                {photoUrl ? (
                  <View style={styles.photoBox}>
                    <Image
                      source={{ uri: photoUrl }}
                      style={styles.photo}
                      contentFit="cover"
                      accessibilityLabel={`Zdjęcie: ${record.name}`}
                    />
                    {record.photo?.author || record.photo?.licence ? (
                      <Text style={styles.photoCaption}>
                        {[record.photo.author, record.photo.licence].filter(Boolean).join(' | ')}
                      </Text>
                    ) : null}
                  </View>
                ) : null}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Parametry</Text>
                {parameterEntries.length === 0 ? (
                  <Text style={styles.mutedText}>brak danych</Text>
                ) : (
                  <View style={styles.paramsList}>
                    {parameterEntries.map(([label, value]) => (
                      <View key={label} style={styles.paramRow}>
                        <Text style={styles.paramLabel}>{label}</Text>
                        <Text style={styles.paramValue}>{displayOrMissing(value)}</Text>
                      </View>
                    ))}
                  </View>
                )}

                <EvidenceDisclosure evidence={record.evidence ?? []} label="Dlaczego? (źródło danych)" />
              </View>

              {record.structured_spec ? (
                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Zweryfikowana specyfikacja</Text>
                  <View style={styles.paramsList}>
                    <View style={styles.paramRow}>
                      <Text style={styles.paramLabel}>Kod EAN</Text>
                      <Text style={styles.paramValueTabular}>
                        {displayOrMissing(record.structured_spec.ean)}
                      </Text>
                    </View>
                    <View style={styles.paramRow}>
                      <Text style={styles.paramLabel}>Źródło</Text>
                      <Text style={styles.paramValue}>
                        {displayOrMissing(record.structured_spec.source_kind_label)}
                      </Text>
                    </View>
                    {record.structured_spec.source_ref ? (
                      <View style={styles.paramRow}>
                        <Text style={styles.paramLabel}>Dokument</Text>
                        <Text style={styles.paramValue}>{record.structured_spec.source_ref}</Text>
                      </View>
                    ) : null}
                  </View>
                  <Text style={styles.quoteText}>
                    „{displayOrMissing(record.structured_spec.evidence_quote)}”
                  </Text>
                </View>
              ) : null}

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Opis</Text>
                <Text style={record.description ? styles.bodyText : styles.mutedText}>
                  {displayOrMissing(record.description)}
                </Text>
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Dostępność i obserwacja</Text>
                {watchNotice ? (
                  <Banner variant={watchNotice.variant} message={watchNotice.message} />
                ) : null}

                {isGuest ? (
                  <Text style={styles.mutedText}>
                    Powiadomienia o dostępności rekordu w sklepach wymagają bezpłatnego konta Free.
                  </Text>
                ) : (
                  <>
                    {watchMeta ? (
                      <Text style={styles.metaText}>
                        Aktywne obserwacje: {watchMeta.pending_count} / {watchMeta.limit}
                      </Text>
                    ) : null}

                    {isWatched ? (
                      <DestructiveButton
                        label="Usuń z obserwowanych"
                        variant="outline"
                        loading={watchBusy}
                        onPress={() => {
                          void handleToggleWatch();
                        }}
                      />
                    ) : (
                      <SecondaryButton
                        label="Daj znać, gdy będzie dostępne"
                        loading={watchBusy}
                        onPress={() => {
                          void handleToggleWatch();
                        }}
                      />
                    )}
                  </>
                )}
              </View>

              {canCheckInAdvisor ? (
                <PrimaryButton
                  label="Sprawdź zgodność w Doradcy"
                  onPress={() =>
                    router.push({
                      pathname: '/advisor',
                      params: { species: record.id },
                    } as Href)
                  }
                />
              ) : null}

              <SecondaryButton label="Wróć do katalogu" onPress={() => router.back()} />
            </>
          ) : null}
        </View>
      </ScrollView>
    </>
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
    gap: Spacing.lg,
  },
  loadingCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  card: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  headerRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  headerMain: {
    flex: 1,
    gap: 2,
  },
  recordTitle: {
    color: Colors.text,
    fontSize: 22,
    lineHeight: 28,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  latinName: {
    color: Colors.textMuted,
    fontSize: 15,
    fontStyle: 'italic',
    fontFamily: FontFamily,
  },
  areaBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 4,
    paddingHorizontal: Spacing.sm,
  },
  areaBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  metaText: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  photoBox: {
    gap: Spacing.xs,
  },
  photo: {
    width: '100%',
    height: 200,
    borderRadius: Radius.control,
    backgroundColor: Colors.surfaceSubtle,
  },
  photoCaption: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  sectionTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  paramsList: {
    gap: Spacing.xs,
  },
  paramRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.md,
    paddingVertical: Spacing.xs,
    borderBottomWidth: 1,
    borderBottomColor: Colors.border,
  },
  paramLabel: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  paramValue: {
    flex: 1,
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontWeight: '500',
    textAlign: 'right',
    fontFamily: FontFamily,
  },
  paramValueTabular: {
    flex: 1,
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontWeight: '600',
    textAlign: 'right',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  quoteText: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontStyle: 'italic',
    backgroundColor: Colors.surfaceSubtle,
    padding: Spacing.md,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.border,
    fontFamily: FontFamily,
  },
  bodyText: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
});
