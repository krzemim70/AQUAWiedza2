import { useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup, EvidenceDisclosure } from '@/components/aquarium';
import {
  Banner,
  CheckboxField,
  GuestAccountCard,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ADVISOR_PH_BAND_OPTIONS,
  ADVISOR_SIZE_BAND_OPTIONS,
  ADVISOR_TEMP_BAND_OPTIONS,
  mapAdvisorReportView,
  type AdvisorTone,
} from '@/lib/advisor';
import {
  ApiRequestError,
  type AdvisorCheckPayload,
  type AdvisorCheckReport,
  type CatalogSearchHitItem,
  type TankSizeBand,
  type TankSummary,
} from '@/lib/api';
import { parseVolumeLiters } from '@/lib/aquarium';
import {
  findLocalCatalogRecord,
  mapCatalogAreaLabel,
  searchLocalBundle,
} from '@/lib/knowledgeBundle';
import { useSession } from '@/state/session';

type AdvisorMode = 'tank' | 'species';

type SelectedSpecies = {
  area: 'fauna' | 'flora';
  id: string;
  name: string;
};

const MODE_OPTIONS: readonly { value: AdvisorMode; label: string }[] = [
  { value: 'tank', label: 'Mój zbiornik' },
  { value: 'species', label: 'Wybrane gatunki' },
] as const;

function readSingleParam(value?: string | string[]): string {
  const single = Array.isArray(value) ? value[0] : value;
  return typeof single === 'string' ? single.trim() : '';
}

function toneColors(tone: AdvisorTone) {
  if (tone === 'danger') {
    return { bg: Colors.dangerBg, border: Colors.dangerBorder, text: Colors.danger };
  }
  if (tone === 'warning') {
    return { bg: Colors.warningBg, border: Colors.warningBorder, text: Colors.warning };
  }
  if (tone === 'success') {
    return { bg: Colors.successBg, border: Colors.successBorder, text: Colors.success };
  }
  return { bg: Colors.infoBg, border: Colors.infoBorder, text: Colors.info };
}

export default function AdvisorScreen() {
  const router = useRouter();
  const routeParams = useLocalSearchParams<{
    tankId?: string | string[];
    species?: string | string[];
    volume?: string | string[];
  }>();

  const initialTankIdRaw = readSingleParam(routeParams.tankId);
  const initialSpeciesRaw = readSingleParam(routeParams.species);
  const initialVolumeRaw = readSingleParam(routeParams.volume);

  const parsedInitialTankId = initialTankIdRaw ? Number.parseInt(initialTankIdRaw, 10) : Number.NaN;
  const initialMode: AdvisorMode =
    initialSpeciesRaw !== '' && !Number.isInteger(parsedInitialTankId) ? 'species' : 'tank';

  const { api, isAuthenticated, isGuest, kbBundle } = useSession();

  const [mode, setMode] = useState<AdvisorMode>(initialMode);
  const [tanks, setTanks] = useState<TankSummary[]>([]);
  const [tanksLoading, setTanksLoading] = useState(false);
  const [selectedTankId, setSelectedTankId] = useState<number | null>(
    Number.isInteger(parsedInitialTankId) && parsedInitialTankId > 0 ? parsedInitialTankId : null
  );

  const [selectedSpecies, setSelectedSpecies] = useState<SelectedSpecies[]>(() => {
    if (initialSpeciesRaw === '') {
      return [];
    }
    const ids = initialSpeciesRaw
      .split(',')
      .map((item) => item.trim().toUpperCase())
      .filter((item) => item !== '');
    return Array.from(new Set(ids)).map((id) => {
      const area: 'fauna' | 'flora' = id.startsWith('FL') ? 'flora' : 'fauna';
      return { area, id, name: id };
    });
  });

  const [candidate, setCandidate] = useState<SelectedSpecies | null>(null);
  const [speciesSearch, setSpeciesSearch] = useState('');
  const [onlineMatches, setOnlineMatches] = useState<CatalogSearchHitItem[]>([]);
  const [searchingOnline, setSearchingOnline] = useState(false);

  const [volumeInput, setVolumeInput] = useState(initialVolumeRaw);
  const [sizeBand, setSizeBand] = useState<TankSizeBand | null>(null);
  const [tempBand, setTempBand] = useState<'cold' | 'temperate' | 'warm' | null>(null);
  const [phBand, setPhBand] = useState<'acidic' | 'neutral' | 'alkaline' | null>(null);
  const [co2Dosing, setCo2Dosing] = useState(false);

  const [checking, setChecking] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [report, setReport] = useState<AdvisorCheckReport | null>(null);

  // Uzupełnienie nazw wybranych gatunków z lokalnej paczki offline, gdy przyszły z parametrów trasy.
  useEffect(() => {
    if (!kbBundle) {
      return;
    }
    setSelectedSpecies((prev) =>
      prev.map((item) => {
        if (item.name !== item.id) {
          return item;
        }
        const found = findLocalCatalogRecord(kbBundle.payload, item.area, item.id);
        return found ? { ...item, name: found.name } : item;
      })
    );
  }, [kbBundle]);

  useEffect(() => {
    if (!isAuthenticated) {
      setTanks([]);
      return;
    }
    let cancelled = false;
    setTanksLoading(true);
    void (async () => {
      try {
        const list = await api.getTanks();
        if (!cancelled) {
          setTanks(list.data);
          setSelectedTankId((prev) => {
            if (prev && list.data.some((t) => t.id === prev)) {
              return prev;
            }
            return list.data[0]?.id ?? null;
          });
        }
      } catch {
        // Błąd pobierania zbiorników obsłuży próba sprawdzenia lub stan pusty.
      } finally {
        if (!cancelled) {
          setTanksLoading(false);
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [api, isAuthenticated]);

  const localSpeciesMatches = useMemo<CatalogSearchHitItem[]>(() => {
    if (!kbBundle || speciesSearch.trim().length < 2) {
      return [];
    }
    const faunaHits = searchLocalBundle(kbBundle.payload, speciesSearch, {
      area: 'fauna',
      limit: 6,
    }).hits;
    const floraHits = searchLocalBundle(kbBundle.payload, speciesSearch, {
      area: 'flora',
      limit: 6,
    }).hits;
    return [...faunaHits, ...floraHits].slice(0, 8);
  }, [kbBundle, speciesSearch]);

  const pickerMatches = localSpeciesMatches.length > 0 ? localSpeciesMatches : onlineMatches;

  async function handleSearchSpeciesOnline() {
    const trimmed = speciesSearch.trim();
    if (trimmed.length < 2) {
      return;
    }
    setSearchingOnline(true);
    try {
      const [faunaRes, floraRes] = await Promise.all([
        api.searchCatalog(trimmed, { area: 'fauna', limit: 6 }),
        api.searchCatalog(trimmed, { area: 'flora', limit: 6 }),
      ]);
      setOnlineMatches([...faunaRes.data, ...floraRes.data].slice(0, 8));
    } catch {
      setOnlineMatches([]);
    } finally {
      setSearchingOnline(false);
    }
  }

  function handlePickSpecies(hit: CatalogSearchHitItem) {
    const area: 'fauna' | 'flora' = hit.area === 'flora' ? 'flora' : 'fauna';
    const picked: SelectedSpecies = {
      area,
      id: hit.id,
      name: hit.name,
    };

    if (mode === 'tank') {
      setCandidate(picked);
    } else {
      setSelectedSpecies((prev) =>
        prev.some((item) => item.id === picked.id && item.area === picked.area)
          ? prev
          : [...prev, picked]
      );
    }
    setSpeciesSearch('');
    setOnlineMatches([]);
    setFormError(null);
  }

  async function handleCheckCompatibility() {
    setFormError(null);
    setReport(null);

    const payload: AdvisorCheckPayload = {};

    if (mode === 'tank') {
      if (!selectedTankId) {
        setFormError('Wybierz zapisany zbiornik albo przełącz na tryb wybranych gatunków.');
        return;
      }
      payload.tank_id = selectedTankId;
      if (candidate) {
        payload.candidate = {
          area: candidate.area,
          id: candidate.id,
          quantity: 1,
        };
      }
    } else {
      if (selectedSpecies.length === 0) {
        setFormError('Dodaj co najmniej jeden gatunek fauny lub roślinę do sprawdzenia.');
        return;
      }
      payload.items = selectedSpecies.map((item) => ({
        area: item.area,
        id: item.id,
        quantity: 1,
      }));
      if (volumeInput.trim() !== '') {
        const parsedVolume = parseVolumeLiters(volumeInput);
        if (!parsedVolume.ok) {
          setFormError(parsedVolume.error);
          return;
        }
        payload.volume_liters = parsedVolume.value;
      } else if (sizeBand) {
        payload.size_band = sizeBand;
      }
      if (tempBand) {
        payload.temp_band = tempBand;
      }
      if (phBand) {
        payload.ph_band = phBand;
      }
      payload.co2_dosing = co2Dosing;
    }

    setChecking(true);
    try {
      const response = await api.checkAdvisor(payload);
      setReport(response);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          const firstField = Object.values(error.fieldErrors)[0]?.[0];
          setFormError(firstField ?? error.message);
        }
      } else {
        setFormError('Brak połączenia');
      }
    } finally {
      setChecking(false);
    }
  }

  if (isGuest) {
    return (
      <ScrollView contentContainerStyle={styles.content}>
        <View style={styles.container}>
          <GuestAccountCard
            onRegister={() => router.push('/(auth)/register')}
            onLogin={() => router.push('/(auth)/login')}
          />

          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Doradca obsady</Text>
            <Text style={styles.mutedText}>
              Sprawdzenie zgodności obsady zbiornika, pasm temperatury i pH z jawnym dowodem
              „Dlaczego?” z bazy wiedzy wymaga bezpłatnego konta Free.
            </Text>
          </View>
        </View>
      </ScrollView>
    );
  }

  const tankOptions = tanks.map((tank) => ({
    value: tank.id,
    label: tank.volume_liters ? `${tank.name} (${tank.volume_liters} l)` : tank.name,
  }));

  const reportView = report ? mapAdvisorReportView(report) : null;

  return (
    <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
      <View style={styles.container}>
        {formError ? <Banner variant="error" message={formError} /> : null}

        <View style={styles.card}>
          <Text style={styles.sectionTitle}>Tryb sprawdzenia</Text>
          <ChoiceChipGroup
            options={MODE_OPTIONS}
            selected={mode}
            onSelect={(next) => {
              setMode(next);
              setFormError(null);
              setReport(null);
            }}
          />

          {mode === 'tank' ? (
            <>
              <View style={styles.fieldBlock}>
                <Text style={styles.fieldLabel}>Zbiornik</Text>
                {tanksLoading ? (
                  <View style={styles.loadingRow}>
                    <ActivityIndicator size="small" color={Colors.accent} />
                    <Text style={styles.mutedText}>Wczytywanie zbiorników…</Text>
                  </View>
                ) : tanks.length === 0 ? (
                  <View style={styles.stackBlock}>
                    <Text style={styles.mutedText}>
                      Nie masz jeszcze zapisanego zbiornika. Dodaj go w zakładce Zbiorniki lub
                      porównaj wybrane gatunki.
                    </Text>
                    <SecondaryButton
                      label="Przejdź do zbiorników"
                      onPress={() => router.push('/(tabs)/zbiorniki')}
                    />
                  </View>
                ) : (
                  <ChoiceChipGroup
                    options={tankOptions}
                    selected={selectedTankId}
                    onSelect={setSelectedTankId}
                  />
                )}
              </View>

              <View style={styles.fieldBlock}>
                <Text style={styles.fieldLabel}>
                  Opcjonalny gatunek lub roślina do sprawdzenia przed dodaniem
                </Text>
                {candidate ? (
                  <View style={styles.selectedRow}>
                    <Pressable
                      accessibilityRole="button"
                      onPress={() => setCandidate(null)}
                      style={({ pressed }) => [styles.selectedChip, pressed && styles.pressed]}>
                      <Text style={styles.selectedChipText}>
                        {candidate.name} ({candidate.id}) x
                      </Text>
                    </Pressable>
                  </View>
                ) : null}
                <TextField
                  label="Szukaj kandydata"
                  value={speciesSearch}
                  onChangeText={(value) => {
                    setSpeciesSearch(value);
                    setOnlineMatches([]);
                  }}
                  placeholder="np. Bojownik, Neon Innesa, Anubias"
                />
              </View>
            </>
          ) : (
            <>
              <View style={styles.fieldBlock}>
                <Text style={styles.fieldLabel}>Wybrane gatunki i rośliny</Text>
                {selectedSpecies.length === 0 ? (
                  <Text style={styles.mutedText}>
                    Wyszukaj i dodaj gatunki lub rośliny poniżej.
                  </Text>
                ) : (
                  <View style={styles.selectedRow}>
                    {selectedSpecies.map((item) => (
                      <Pressable
                        key={`${item.area}-${item.id}`}
                        accessibilityRole="button"
                        accessibilityLabel={`Usuń ${item.name}`}
                        onPress={() =>
                          setSelectedSpecies((prev) =>
                            prev.filter((entry) => !(entry.area === item.area && entry.id === item.id))
                          )
                        }
                        style={({ pressed }) => [styles.selectedChip, pressed && styles.pressed]}>
                        <Text style={styles.selectedChipText}>
                          {item.name} ({item.id}) x
                        </Text>
                      </Pressable>
                    ))}
                  </View>
                )}

                <TextField
                  label="Dodaj gatunek lub roślinę"
                  value={speciesSearch}
                  onChangeText={(value) => {
                    setSpeciesSearch(value);
                    setOnlineMatches([]);
                  }}
                  placeholder="np. Neon Innesa, Bojownik, Kirysek"
                />
              </View>
            </>
          )}

          {speciesSearch.trim().length >= 2 ? (
            <View style={styles.matchesBox}>
              {pickerMatches.length > 0 ? (
                pickerMatches.map((hit) => (
                  <Pressable
                    key={`${hit.area}-${hit.id}`}
                    accessibilityRole="button"
                    onPress={() => handlePickSpecies(hit)}
                    style={({ pressed }) => [styles.matchRow, pressed && styles.matchRowPressed]}>
                    <View style={styles.matchMain}>
                      <Text style={styles.matchName}>{hit.name}</Text>
                      <Text style={styles.matchMeta}>
                        {mapCatalogAreaLabel(hit.area)} | {hit.id}
                      </Text>
                    </View>
                    <Text style={styles.matchAction}>Wybierz</Text>
                  </Pressable>
                ))
              ) : (
                <View style={styles.stackBlock}>
                  <Text style={styles.mutedText}>
                    Brak dopasowań w lokalnej paczce dla „{speciesSearch.trim()}”.
                  </Text>
                  <SecondaryButton
                    label="Szukaj w API katalogu"
                    loading={searchingOnline}
                    onPress={() => {
                      void handleSearchSpeciesOnline();
                    }}
                  />
                </View>
              )}
            </View>
          ) : null}

          {mode === 'species' ? (
            <View style={styles.optionalContextBlock}>
              <TextField
                label="Litraż zbiornika w litrach (opcjonalnie)"
                value={volumeInput}
                onChangeText={setVolumeInput}
                placeholder="np. 60"
                keyboardType="number-pad"
              />

              {volumeInput.trim() === '' ? (
                <View style={styles.fieldBlock}>
                  <Text style={styles.fieldLabel}>Lub pasmo wielkości (opcjonalnie)</Text>
                  <ChoiceChipGroup
                    options={ADVISOR_SIZE_BAND_OPTIONS}
                    selected={sizeBand}
                    onSelect={(next) => setSizeBand((prev) => (prev === next ? null : next))}
                  />
                </View>
              ) : null}

              <View style={styles.fieldBlock}>
                <Text style={styles.fieldLabel}>Pasmo temperatury (opcjonalnie)</Text>
                <ChoiceChipGroup
                  options={ADVISOR_TEMP_BAND_OPTIONS}
                  selected={tempBand}
                  onSelect={(next) => setTempBand((prev) => (prev === next ? null : next))}
                />
              </View>

              <View style={styles.fieldBlock}>
                <Text style={styles.fieldLabel}>Pasmo pH (opcjonalnie)</Text>
                <ChoiceChipGroup
                  options={ADVISOR_PH_BAND_OPTIONS}
                  selected={phBand}
                  onSelect={(next) => setPhBand((prev) => (prev === next ? null : next))}
                />
              </View>

              <CheckboxField
                checked={co2Dosing}
                onToggle={() => setCo2Dosing((prev) => !prev)}
                label="Zbiornik ma dozowanie CO2"
              />
            </View>
          ) : null}

          <PrimaryButton
            label="Sprawdź zgodność"
            loading={checking}
            onPress={() => {
              void handleCheckCompatibility();
            }}
          />
        </View>

        {reportView ? (
          <>
            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Wynik sprawdzenia</Text>

              <View
                style={[
                  styles.verdictBox,
                  {
                    backgroundColor: toneColors(reportView.verdictTone).bg,
                    borderColor: toneColors(reportView.verdictTone).border,
                  },
                ]}>
                <Text
                  style={[
                    styles.verdictText,
                    { color: toneColors(reportView.verdictTone).text },
                  ]}>
                  {reportView.verdictLabel}
                </Text>
                {!reportView.assessed ? (
                  <Text style={styles.mutedText}>
                    Za mało danych w obsadzie lub ustawieniach zbiornika, aby wykonać porównanie.
                  </Text>
                ) : null}
              </View>

              <View style={styles.countsGrid}>
                <View style={styles.countTile}>
                  <Text style={styles.countLabel}>Konflikty</Text>
                  <Text style={styles.countValue}>{reportView.counts.conflict}</Text>
                </View>
                <View style={styles.countTile}>
                  <Text style={styles.countLabel}>Ostrzeżenia</Text>
                  <Text style={styles.countValue}>{reportView.counts.warning}</Text>
                </View>
                <View style={styles.countTile}>
                  <Text style={styles.countLabel}>Informacje</Text>
                  <Text style={styles.countValue}>{reportView.counts.info}</Text>
                </View>
                <View style={styles.countTile}>
                  <Text style={styles.countLabel}>Brak danych</Text>
                  <Text style={styles.countValue}>{reportView.unknownCount}</Text>
                </View>
              </View>
            </View>

            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Uwagi i ostrzeżenia</Text>
              {reportView.findings.length === 0 ? (
                <Text style={styles.mutedText}>
                  Brak uwag dla sprawdzanych rekordów i pasm katalogowych.
                </Text>
              ) : (
                <View style={styles.findingsList}>
                  {reportView.findings.map((finding) => {
                    const palette = toneColors(finding.tone);
                    return (
                      <View
                        key={finding.key}
                        style={[
                          styles.findingCard,
                          { borderColor: palette.border, backgroundColor: palette.bg },
                        ]}>
                        <View style={styles.findingHeader}>
                          <Text style={[styles.findingSeverity, { color: palette.text }]}>
                            {finding.severityLabel}
                          </Text>
                          <Text style={styles.findingCheck}>{finding.checkLabel}</Text>
                        </View>
                        <Text style={styles.findingText}>{finding.text}</Text>
                        {finding.ids.length > 0 ? (
                          <View style={styles.findingLinksRow}>
                            {finding.ids.map((id) => {
                              const area = id.startsWith('FL') ? 'flora' : 'fauna';
                              return (
                                <Pressable
                                  key={`${finding.key}-${id}`}
                                  accessibilityRole="button"
                                  onPress={() =>
                                    router.push({
                                      pathname: '/catalog/[area]/[id]',
                                      params: { area, id },
                                    } as Href)
                                  }
                                  style={({ pressed }) => [
                                    styles.idPill,
                                    pressed && styles.pressed,
                                  ]}>
                                  <Text style={styles.idPillText}>Karta {id}</Text>
                                </Pressable>
                              );
                            })}
                          </View>
                        ) : null}
                        <EvidenceDisclosure evidence={finding.evidence} label="Dlaczego?" />
                      </View>
                    );
                  })}
                </View>
              )}
            </View>

            {reportView.rows.length > 0 ? (
              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Zakres kontroli katalogowej</Text>
                <View style={styles.rowsList}>
                  {reportView.rows.map((row) => (
                    <View key={row.check} style={styles.checkRow}>
                      <Text style={styles.checkRowLabel}>{row.label}</Text>
                      <Text style={styles.checkRowStats}>
                        Sprawdzono: {row.checked}
                        {row.noData > 0 ? ` | brak danych: ${row.noData}` : ''}
                      </Text>
                    </View>
                  ))}
                </View>
              </View>
            ) : null}
          </>
        ) : null}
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
    gap: Spacing.lg,
  },
  card: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  sectionTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  fieldBlock: {
    gap: Spacing.xs,
  },
  fieldLabel: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  loadingRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  stackBlock: {
    gap: Spacing.sm,
  },
  selectedRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  selectedChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.xs,
    borderRadius: Radius.control,
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accent,
  },
  selectedChipText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  matchesBox: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    backgroundColor: Colors.surfaceSubtle,
    padding: Spacing.sm,
    gap: Spacing.xs,
  },
  matchRow: {
    minHeight: TouchTarget.min,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
  },
  matchRowPressed: {
    backgroundColor: Colors.accentSoftBg,
  },
  matchMain: {
    flex: 1,
    gap: 2,
  },
  matchName: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  matchMeta: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  matchAction: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  optionalContextBlock: {
    gap: Spacing.md,
    paddingTop: Spacing.sm,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  verdictBox: {
    borderWidth: 1,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  verdictText: {
    fontSize: 16,
    lineHeight: 22,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  countsGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  countTile: {
    minWidth: 110,
    flexGrow: 1,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.sm,
    gap: 2,
  },
  countLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  countValue: {
    color: Colors.text,
    fontSize: 18,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  findingsList: {
    gap: Spacing.md,
  },
  findingCard: {
    borderWidth: 1,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  findingHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  findingSeverity: {
    fontSize: 13,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  findingCheck: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  findingText: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 22,
    fontFamily: FontFamily,
  },
  findingLinksRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  idPill: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.sm,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    backgroundColor: Colors.surface,
  },
  idPillText: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  rowsList: {
    gap: Spacing.xs,
  },
  checkRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: Spacing.sm,
    paddingVertical: Spacing.xs,
    borderBottomWidth: 1,
    borderBottomColor: Colors.border,
  },
  checkRowLabel: {
    color: Colors.text,
    fontSize: 14,
    fontFamily: FontFamily,
  },
  checkRowStats: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
