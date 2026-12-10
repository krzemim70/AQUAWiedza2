import { useLocalSearchParams } from 'expo-router';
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
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ADVISOR_PH_BAND_OPTIONS,
  ADVISOR_SIZE_BAND_OPTIONS,
  ADVISOR_TEMP_BAND_OPTIONS,
  mapAdvisorCheckLabel,
  mapAdvisorReportView,
  mapAdvisorSeverityLabel,
  mapAdvisorSeverityTone,
  type AdvisorTone,
} from '@/lib/advisor';
import {
  ApiRequestError,
  type AdvisorFindingItem,
  type CatalogSearchHitItem,
  type PlanDetail,
  type PlanPhBand,
  type PlanSimulationReport,
  type PlanTempBand,
  type SimulatePlanPayload,
  type TankSizeBand,
} from '@/lib/api';
import { parseVolumeLiters } from '@/lib/aquarium';
import { mapCatalogAreaLabel, searchLocalBundle } from '@/lib/knowledgeBundle';
import { displayOrMissing } from '@/lib/plan';
import { useSession } from '@/state/session';

type DraftChange = {
  area: 'fauna' | 'flora';
  catalog_id: string;
  name: string;
  quantity: number;
};

function readPlanId(raw?: string | string[]): number | null {
  const single = Array.isArray(raw) ? raw[0] : raw;
  if (!single) {
    return null;
  }
  const parsed = Number.parseInt(single, 10);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : null;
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

function FindingCard({ finding }: { finding: AdvisorFindingItem }) {
  const tone = mapAdvisorSeverityTone(finding.severity);
  const palette = toneColors(tone);
  return (
    <View
      style={[
        styles.findingCard,
        { borderColor: palette.border, backgroundColor: palette.bg },
      ]}>
      <View style={styles.findingHeader}>
        <Text style={[styles.findingSeverity, { color: palette.text }]}>
          {mapAdvisorSeverityLabel(finding.severity)}
        </Text>
        <Text style={styles.findingCheck}>{mapAdvisorCheckLabel(finding.check)}</Text>
      </View>
      <Text style={styles.findingText}>{displayOrMissing(finding.text)}</Text>
      <EvidenceDisclosure evidence={finding.evidence ?? []} label="Dlaczego?" />
    </View>
  );
}

export default function PlanSimulateScreen() {
  const params = useLocalSearchParams<{ id?: string | string[] }>();
  const planId = readPlanId(params.id);
  const { api, kbBundle } = useSession();

  const [plan, setPlan] = useState<PlanDetail | null>(null);
  const [loadingPlan, setLoadingPlan] = useState(true);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  const [changes, setChanges] = useState<DraftChange[]>([]);
  const [litersInput, setLitersInput] = useState('');
  const [sizeBand, setSizeBand] = useState<TankSizeBand | null>(null);
  const [tempBand, setTempBand] = useState<PlanTempBand | null>(null);
  const [phBand, setPhBand] = useState<PlanPhBand | null>(null);
  const [co2Dosing, setCo2Dosing] = useState(false);

  const [speciesSearch, setSpeciesSearch] = useState('');
  const [onlineMatches, setOnlineMatches] = useState<CatalogSearchHitItem[]>([]);
  const [searchingOnline, setSearchingOnline] = useState(false);

  const [simulating, setSimulating] = useState(false);
  const [result, setResult] = useState<PlanSimulationReport | null>(null);

  useEffect(() => {
    if (!planId) {
      setLoadingPlan(false);
      setErrorMessage('Nieprawidłowy identyfikator planu.');
      return;
    }
    let cancelled = false;
    setLoadingPlan(true);
    void (async () => {
      try {
        const fetched = await api.getPlan(planId);
        if (!cancelled) {
          setPlan(fetched);
          setLitersInput(fetched.liters !== null ? String(fetched.liters) : '');
          if (
            fetched.size_band === 'nano' ||
            fetched.size_band === 'small' ||
            fetched.size_band === 'medium' ||
            fetched.size_band === 'large' ||
            fetched.size_band === 'huge'
          ) {
            setSizeBand(fetched.size_band);
          }
          if (
            fetched.temp_band === 'cold' ||
            fetched.temp_band === 'temperate' ||
            fetched.temp_band === 'warm'
          ) {
            setTempBand(fetched.temp_band);
          }
          if (
            fetched.ph_band === 'acidic' ||
            fetched.ph_band === 'neutral' ||
            fetched.ph_band === 'alkaline'
          ) {
            setPhBand(fetched.ph_band);
          }
        }
      } catch (error) {
        if (!cancelled) {
          setErrorMessage(
            error instanceof ApiRequestError ? error.message : 'Brak połączenia'
          );
        }
      } finally {
        if (!cancelled) {
          setLoadingPlan(false);
        }
      }
    })();

    return () => {
      cancelled = true;
    };
  }, [api, planId]);

  const localMatches = useMemo<CatalogSearchHitItem[]>(() => {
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

  const pickerMatches = localMatches.length > 0 ? localMatches : onlineMatches;

  async function handleSearchOnline() {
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

  function handlePickCandidate(hit: CatalogSearchHitItem) {
    const area: 'fauna' | 'flora' = hit.area === 'flora' ? 'flora' : 'fauna';
    setChanges((prev) => {
      const existing = prev.find((c) => c.area === area && c.catalog_id === hit.id);
      if (existing) {
        return prev.map((c) =>
          c.area === area && c.catalog_id === hit.id
            ? { ...c, quantity: c.quantity + 1 }
            : c
        );
      }
      const inPlan = plan?.items.find((i) => i.area === area && i.catalog_id === hit.id);
      return [
        ...prev,
        {
          area,
          catalog_id: hit.id,
          name: hit.name,
          quantity: (inPlan?.quantity ?? 0) + 1,
        },
      ];
    });
    setSpeciesSearch('');
    setOnlineMatches([]);
  }

  function handleMarkRemoveExisting(area: 'fauna' | 'flora', catalogId: string, name: string) {
    setChanges((prev) => {
      const exists = prev.some((c) => c.area === area && c.catalog_id === catalogId);
      if (exists) {
        return prev.map((c) =>
          c.area === area && c.catalog_id === catalogId ? { ...c, quantity: 0 } : c
        );
      }
      return [...prev, { area, catalog_id: catalogId, name, quantity: 0 }];
    });
  }

  async function handleRunSimulation() {
    if (!planId) {
      return;
    }
    setErrorMessage(null);
    const payload: SimulatePlanPayload = {
      changes: changes.map((c) => ({
        area: c.area,
        catalog_id: c.catalog_id,
        quantity: c.quantity,
      })),
      co2_dosing: co2Dosing,
    };

    if (litersInput.trim() !== '') {
      const parsed = parseVolumeLiters(litersInput);
      if (!parsed.ok) {
        setErrorMessage(parsed.error);
        return;
      }
      payload.liters = parsed.value;
    } else if (sizeBand) {
      payload.size_band = sizeBand;
    }
    if (tempBand !== null) {
      payload.temp_band = tempBand;
    }
    if (phBand !== null) {
      payload.ph_band = phBand;
    }

    setSimulating(true);
    try {
      const sim = await api.simulatePlan(planId, payload);
      setResult(sim);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          const firstField = Object.values(error.fieldErrors)[0]?.[0];
          setErrorMessage(firstField ?? error.message);
        }
      } else {
        setErrorMessage('Brak połączenia');
      }
    } finally {
      setSimulating(false);
    }
  }

  const baselineView = result ? mapAdvisorReportView(result.baseline) : null;
  const simulatedView = result ? mapAdvisorReportView(result.simulated) : null;

  return (
    <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
      <View style={styles.container}>
        <Banner
          variant="info"
          message="Symulacja działa na kopii planu. Zapisany plan w bazie danych nie zostanie zmieniony."
        />

        {errorMessage ? <Banner variant="error" message={errorMessage} /> : null}

        {loadingPlan ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie danych planu…</Text>
          </View>
        ) : plan ? (
          <>
            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Zmiany obsady do zasymulowania</Text>

              {plan.items.length > 0 ? (
                <View style={styles.fieldBlock}>
                  <Text style={styles.fieldLabel}>
                    Obecna obsada w planie (dotknij, aby zasymulować usunięcie)
                  </Text>
                  <View style={styles.chipsRow}>
                    {plan.items.map((item) => {
                      const area: 'fauna' | 'flora' = item.area === 'flora' ? 'flora' : 'fauna';
                      const label = displayOrMissing(item.name);
                      return (
                        <Pressable
                          key={`${area}-${item.catalog_id}`}
                          accessibilityRole="button"
                          onPress={() => handleMarkRemoveExisting(area, item.catalog_id, label)}
                          style={({ pressed }) => [styles.existingChip, pressed && styles.pressed]}>
                          <Text style={styles.existingChipText}>
                            {label} ({item.quantity})
                          </Text>
                        </Pressable>
                      );
                    })}
                  </View>
                </View>
              ) : null}

              {changes.length > 0 ? (
                <View style={styles.changesList}>
                  <Text style={styles.fieldLabel}>Zaplanowane zmiany na kopii</Text>
                  {changes.map((change) => (
                    <View key={`${change.area}-${change.catalog_id}`} style={styles.changeRow}>
                      <View style={styles.changeMain}>
                        <Text style={styles.changeName}>{change.name}</Text>
                        <Text style={styles.itemMeta}>
                          {change.quantity === 0
                            ? 'Usunięcie w symulacji (0 szt.)'
                            : `Docelowa ilość: ${change.quantity} szt.`}
                        </Text>
                      </View>
                      <View style={styles.stepper}>
                        <Pressable
                          accessibilityRole="button"
                          accessibilityLabel={`Zmniejsz ilość ${change.name}`}
                          onPress={() =>
                            setChanges((prev) =>
                              prev.map((c) =>
                                c.area === change.area && c.catalog_id === change.catalog_id
                                  ? { ...c, quantity: Math.max(0, c.quantity - 1) }
                                  : c
                              )
                            )
                          }
                          style={({ pressed }) => [styles.stepButton, pressed && styles.pressed]}>
                          <Text style={styles.stepButtonText}>-</Text>
                        </Pressable>
                        <Pressable
                          accessibilityRole="button"
                          accessibilityLabel={`Zwiększ ilość ${change.name}`}
                          onPress={() =>
                            setChanges((prev) =>
                              prev.map((c) =>
                                c.area === change.area && c.catalog_id === change.catalog_id
                                  ? { ...c, quantity: c.quantity + 1 }
                                  : c
                              )
                            )
                          }
                          style={({ pressed }) => [styles.stepButton, pressed && styles.pressed]}>
                          <Text style={styles.stepButtonText}>+</Text>
                        </Pressable>
                        <Pressable
                          accessibilityRole="button"
                          accessibilityLabel={`Cofnij zmianę ${change.name}`}
                          onPress={() =>
                            setChanges((prev) =>
                              prev.filter(
                                (c) =>
                                  !(c.area === change.area && c.catalog_id === change.catalog_id)
                              )
                            )
                          }
                          style={({ pressed }) => [styles.stepButton, pressed && styles.pressed]}>
                          <Text style={styles.stepButtonText}>x</Text>
                        </Pressable>
                      </View>
                    </View>
                  ))}
                </View>
              ) : null}

              <TextField
                label="Dodaj gatunek lub roślinę do symulacji"
                value={speciesSearch}
                onChangeText={(value) => {
                  setSpeciesSearch(value);
                  setOnlineMatches([]);
                }}
                placeholder="np. Bojownik, Neon Innesa, Anubias"
              />

              {speciesSearch.trim().length >= 2 ? (
                <View style={styles.matchesBox}>
                  {pickerMatches.length > 0 ? (
                    pickerMatches.map((hit) => (
                      <Pressable
                        key={`${hit.area}-${hit.id}`}
                        accessibilityRole="button"
                        onPress={() => handlePickCandidate(hit)}
                        style={({ pressed }) => [
                          styles.matchRow,
                          pressed && styles.matchRowPressed,
                        ]}>
                        <View style={styles.changeMain}>
                          <Text style={styles.changeName}>{hit.name}</Text>
                          <Text style={styles.itemMeta}>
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
                          void handleSearchOnline();
                        }}
                      />
                    </View>
                  )}
                </View>
              ) : null}

              <TextField
                label="Testowy litraż (l, opcjonalnie)"
                value={litersInput}
                onChangeText={setLitersInput}
                placeholder="np. 112"
                keyboardType="number-pad"
              />

              {litersInput.trim() === '' ? (
                <View style={styles.fieldBlock}>
                  <Text style={styles.fieldLabel}>Lub pasmo wielkości</Text>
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
                label="Dozowanie CO2 w symulowanym wariancie"
              />

              <PrimaryButton
                label="Uruchom symulację"
                loading={simulating}
                onPress={() => {
                  void handleRunSimulation();
                }}
              />
            </View>

            {result && baselineView && simulatedView ? (
              <>
                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Porównanie wyników</Text>
                  <Text style={styles.mutedText}>
                    Kontekst symulacji: {displayOrMissing(result.context.size_band_label)}
                    {result.context.liters ? ` (${result.context.liters} l)` : ''} | Zapisano w
                    bazie: {result.persisted ? 'tak' : 'nie (kopia)'}
                  </Text>

                  <View style={styles.compareGrid}>
                    <View style={styles.compareTile}>
                      <Text style={styles.compareEyebrow}>Plan obecny</Text>
                      <Text style={styles.compareVerdict}>{baselineView.verdictLabel}</Text>
                      <Text style={styles.itemMeta}>
                        Konflikty: {baselineView.counts.conflict} | Ostrz.:{' '}
                        {baselineView.counts.warning}
                      </Text>
                    </View>
                    <View style={styles.compareTile}>
                      <Text style={styles.compareEyebrow}>Po symulacji</Text>
                      <Text style={styles.compareVerdict}>{simulatedView.verdictLabel}</Text>
                      <Text style={styles.itemMeta}>
                        Konflikty: {simulatedView.counts.conflict} | Ostrz.:{' '}
                        {simulatedView.counts.warning}
                      </Text>
                    </View>
                  </View>
                </View>

                {result.diff.added_findings.length > 0 ? (
                  <View style={styles.card}>
                    <Text style={styles.sectionTitle}>Nowe ostrzeżenia po zmianie</Text>
                    <View style={styles.findingsList}>
                      {result.diff.added_findings.map((finding) => (
                        <FindingCard key={`add-${finding.key}`} finding={finding} />
                      ))}
                    </View>
                  </View>
                ) : null}

                {result.diff.resolved_findings.length > 0 ? (
                  <View style={styles.card}>
                    <Text style={styles.sectionTitle}>Rozwiązane uwagi</Text>
                    <View style={styles.findingsList}>
                      {result.diff.resolved_findings.map((finding) => (
                        <FindingCard key={`res-${finding.key}`} finding={finding} />
                      ))}
                    </View>
                  </View>
                ) : null}

                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Wszystkie uwagi po symulacji</Text>
                  {result.simulated.findings.length === 0 ? (
                    <Text style={styles.mutedText}>
                      Brak uwag dla symulowanej obsady i parametrów.
                    </Text>
                  ) : (
                    <View style={styles.findingsList}>
                      {result.simulated.findings.map((finding) => (
                        <FindingCard key={`sim-${finding.key}`} finding={finding} />
                      ))}
                    </View>
                  )}
                </View>
              </>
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
  sectionTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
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
  chipsRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  existingChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.border,
    backgroundColor: Colors.surfaceSubtle,
  },
  existingChipText: {
    color: Colors.text,
    fontSize: 13,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  changesList: {
    gap: Spacing.sm,
  },
  changeRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    backgroundColor: Colors.accentSoftBg,
    borderRadius: Radius.control,
    padding: Spacing.sm,
  },
  changeMain: {
    flex: 1,
    gap: 2,
  },
  changeName: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  itemMeta: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  stepper: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.xs,
  },
  stepButton: {
    minWidth: TouchTarget.min,
    minHeight: TouchTarget.min,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
    alignItems: 'center',
    justifyContent: 'center',
  },
  stepButtonText: {
    color: Colors.text,
    fontSize: 16,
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
  matchAction: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  stackBlock: {
    gap: Spacing.sm,
  },
  compareGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  compareTile: {
    flex: 1,
    minWidth: 140,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: 4,
  },
  compareEyebrow: {
    color: Colors.textMuted,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  compareVerdict: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  findingsList: {
    gap: Spacing.sm,
  },
  findingCard: {
    borderWidth: 1,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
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
    fontFamily: FontFamily,
  },
  findingCheck: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  findingText: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
