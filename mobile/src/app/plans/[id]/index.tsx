import { Stack, useFocusEffect, useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useCallback, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  Platform,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup, EvidenceDisclosure } from '@/components/aquarium';
import {
  Banner,
  DestructiveButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import { mapAdvisorReportView, type AdvisorTone } from '@/lib/advisor';
import {
  ApiRequestError,
  type CatalogSearchHitItem,
  type PlanDetail,
  type PlanItemLine,
  type TankTypeValue,
} from '@/lib/api';
import { parseVolumeLiters, TANK_TYPES } from '@/lib/aquarium';
import { mapPlanSummaryView } from '@/lib/commerce';
import { mapCatalogAreaLabel, searchLocalBundle } from '@/lib/knowledgeBundle';
import { displayOrMissing } from '@/lib/plan';
import { useSession } from '@/state/session';

const TANK_TYPE_OPTIONS = TANK_TYPES.map((type) => ({
  value: type,
  label: type,
}));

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

export default function PlanDetailScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ id?: string | string[] }>();
  const planId = readPlanId(params.id);
  const { api, kbBundle } = useSession();

  const [plan, setPlan] = useState<PlanDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<{
    variant: 'success' | 'error' | 'info';
    message: string;
  } | null>(null);

  const [editOpen, setEditOpen] = useState(false);
  const [editName, setEditName] = useState('');
  const [editType, setEditType] = useState<TankTypeValue>(TANK_TYPES[0]);
  const [editLiters, setEditLiters] = useState('');
  const [savingEdit, setSavingEdit] = useState(false);

  const [speciesSearch, setSpeciesSearch] = useState('');
  const [onlineMatches, setOnlineMatches] = useState<CatalogSearchHitItem[]>([]);
  const [searchingOnline, setSearchingOnline] = useState(false);
  const [busyItemKey, setBusyItemKey] = useState<string | null>(null);
  const [converting, setConverting] = useState(false);
  const [deleting, setDeleting] = useState(false);

  const loadPlan = useCallback(
    async (isRefresh = false) => {
      if (!planId) {
        setLoading(false);
        setLoadError('Nieprawidłowy identyfikator planu.');
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const fetched = await api.getPlan(planId);
        setPlan(fetched);
        setEditName(fetched.name);
        setEditLiters(fetched.liters !== null ? String(fetched.liters) : '');
        const matchedType = TANK_TYPES.find((t) => t === fetched.type);
        setEditType(matchedType ?? TANK_TYPES[0]);
      } catch (error) {
        if (error instanceof ApiRequestError) {
          if (error.status !== 401 && error.code !== 'consents_required') {
            setLoadError(error.message);
          }
        } else {
          setLoadError('Brak połączenia');
        }
      } finally {
        setLoading(false);
        setRefreshing(false);
      }
    },
    [api, planId]
  );

  useFocusEffect(
    useCallback(() => {
      void loadPlan(false);
    }, [loadPlan])
  );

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

  async function handleSaveEdit() {
    if (!plan) {
      return;
    }
    setActionNotice(null);
    const trimmedName = editName.trim();
    if (trimmedName === '') {
      setActionNotice({ variant: 'error', message: 'Podaj nazwę planu.' });
      return;
    }
    let litersValue: number | null | undefined;
    if (editLiters.trim() !== '') {
      const parsed = parseVolumeLiters(editLiters);
      if (!parsed.ok) {
        setActionNotice({ variant: 'error', message: parsed.error });
        return;
      }
      litersValue = parsed.value;
    }

    setSavingEdit(true);
    try {
      const updated = await api.updatePlan(plan.id, {
        name: trimmedName,
        type: editType,
        ...(litersValue !== undefined ? { liters: litersValue } : {}),
        revision: plan.revision,
      });
      setPlan(updated);
      setEditOpen(false);
      setActionNotice({ variant: 'success', message: 'Zapisano zmiany w planie.' });
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setActionNotice({ variant: 'error', message });
      if (error instanceof ApiRequestError && error.status === 409) {
        void loadPlan(true);
      }
    } finally {
      setSavingEdit(false);
    }
  }

  async function handleChangeItem(
    area: 'fauna' | 'flora',
    catalogId: string,
    quantity: number
  ) {
    if (!plan) {
      return;
    }
    const key = `${area}:${catalogId}`;
    setActionNotice(null);
    setBusyItemKey(key);
    try {
      const updated = await api.changePlanItem(plan.id, {
        area,
        catalog_id: catalogId,
        quantity: Math.max(0, quantity),
      });
      setPlan(updated);
      setSpeciesSearch('');
      setOnlineMatches([]);
    } catch (error) {
      const message =
        error instanceof ApiRequestError
          ? Object.values(error.fieldErrors)[0]?.[0] ?? error.message
          : 'Brak połączenia';
      setActionNotice({ variant: 'error', message });
    } finally {
      setBusyItemKey(null);
    }
  }

  function handleAddFromHit(hit: CatalogSearchHitItem) {
    const area: 'fauna' | 'flora' = hit.area === 'flora' ? 'flora' : 'fauna';
    const existing = plan?.items.find((i) => i.area === area && i.catalog_id === hit.id);
    const nextQty = (existing?.quantity ?? 0) + 1;
    void handleChangeItem(area, hit.id, nextQty);
  }

  async function handleConvertPlan() {
    if (!plan) {
      return;
    }
    setActionNotice(null);
    setConverting(true);
    try {
      const result = await api.convertPlan(plan.id);
      setActionNotice({
        variant: 'success',
        message: `Plan został zamieniony w zbiornik „${result.tank.name}”.`,
      });
      await loadPlan(true);
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setActionNotice({ variant: 'error', message });
    } finally {
      setConverting(false);
    }
  }

  async function runDeletePlan() {
    if (!plan) {
      return;
    }
    setDeleting(true);
    try {
      await api.deletePlan(plan.id);
      router.back();
    } catch (error) {
      const message = error instanceof ApiRequestError ? error.message : 'Brak połączenia';
      setActionNotice({ variant: 'error', message });
      setDeleting(false);
    }
  }

  function confirmDeletePlan() {
    if (!plan) {
      return;
    }
    if (Platform.OS === 'web') {
      void runDeletePlan();
      return;
    }
    Alert.alert('Usuń plan', `Czy na pewno chcesz usunąć plan „${plan.name}”?`, [
      { text: 'Anuluj', style: 'cancel' },
      {
        text: 'Usuń',
        style: 'destructive',
        onPress: () => {
          void runDeletePlan();
        },
      },
    ]);
  }

  const summary = plan ? mapPlanSummaryView(plan) : null;
  const compatView = plan ? mapAdvisorReportView(plan.compatibility) : null;

  return (
    <>
      <Stack.Screen options={{ title: plan?.name ?? 'Szczegóły planu' }} />
      <ScrollView
        contentContainerStyle={styles.content}
        keyboardShouldPersistTaps="handled"
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              void loadPlan(true);
            }}
            tintColor={Colors.accent}
          />
        }>
        <View style={styles.container}>
          {loadError ? <Banner variant="error" message={loadError} /> : null}
          {actionNotice ? (
            <Banner variant={actionNotice.variant} message={actionNotice.message} />
          ) : null}

          {loading && !plan ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wczytywanie planu…</Text>
            </View>
          ) : null}

          {plan && summary ? (
            <>
              <View style={styles.card}>
                <View style={styles.headerRow}>
                  <Text style={styles.planTitle}>{summary.name}</Text>
                  <Text style={styles.planVolume}>{summary.volumeLabel}</Text>
                </View>
                <Text style={styles.mutedText}>
                  {summary.typeLabel} | {summary.sizeBandLabel} | {summary.stateLabel}
                </Text>

                {!editOpen ? (
                  <View style={styles.actionsStack}>
                    <PrimaryButton
                      label="Symuluj zmiany obsady (na kopii)"
                      onPress={() =>
                        router.push({
                          pathname: '/plans/[id]/simulate',
                          params: { id: String(plan.id) },
                        } as Href)
                      }
                    />
                    <SecondaryButton
                      label="Lista zakupów i oferty"
                      onPress={() =>
                        router.push({
                          pathname: '/plans/[id]/shopping-list',
                          params: { id: String(plan.id) },
                        } as Href)
                      }
                    />
                    {!summary.isConverted ? (
                      <SecondaryButton
                        label="Edytuj parametry planu"
                        onPress={() => setEditOpen(true)}
                      />
                    ) : null}
                    {summary.convertedTankId ? (
                      <SecondaryButton
                        label="Otwórz utworzony zbiornik"
                        onPress={() =>
                          router.push({
                            pathname: '/tank/[id]',
                            params: { id: String(summary.convertedTankId) },
                          } as Href)
                        }
                      />
                    ) : null}
                  </View>
                ) : (
                  <View style={styles.editBlock}>
                    <TextField
                      label="Nazwa planu"
                      value={editName}
                      onChangeText={setEditName}
                      placeholder="np. Roślinne 160 l"
                    />
                    <View style={styles.fieldBlock}>
                      <Text style={styles.fieldLabel}>Typ akwarium</Text>
                      <ChoiceChipGroup
                        options={TANK_TYPE_OPTIONS}
                        selected={editType}
                        onSelect={setEditType}
                      />
                    </View>
                    <TextField
                      label="Litraż (l)"
                      value={editLiters}
                      onChangeText={setEditLiters}
                      placeholder="np. 160"
                      keyboardType="number-pad"
                    />
                    <View style={styles.actionsStack}>
                      <PrimaryButton
                        label="Zapisz zmiany"
                        loading={savingEdit}
                        onPress={() => {
                          void handleSaveEdit();
                        }}
                      />
                      <SecondaryButton label="Anuluj" onPress={() => setEditOpen(false)} />
                    </View>
                  </View>
                )}
              </View>

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Planowana obsada</Text>
                {plan.items.length === 0 ? (
                  <Text style={styles.mutedText}>
                    Brak pozycji w planie. Wyszukaj i dodaj ryby lub rośliny poniżej.
                  </Text>
                ) : (
                  <View style={styles.itemsList}>
                    {plan.items.map((item: PlanItemLine) => {
                      const area: 'fauna' | 'flora' = item.area === 'flora' ? 'flora' : 'fauna';
                      const key = `${area}:${item.catalog_id}`;
                      const isBusy = busyItemKey === key;

                      return (
                        <View key={key} style={styles.itemRow}>
                          <Pressable
                            accessibilityRole="button"
                            onPress={() =>
                              router.push({
                                pathname: '/catalog/[area]/[id]',
                                params: { area, id: item.catalog_id },
                              } as Href)
                            }
                            style={styles.itemMain}>
                            <Text style={styles.itemName}>{displayOrMissing(item.name)}</Text>
                            <Text style={styles.itemMeta}>
                              {mapCatalogAreaLabel(area)} | {item.catalog_id}
                            </Text>
                          </Pressable>

                          {!summary.isConverted ? (
                            <View style={styles.stepper}>
                              <Pressable
                                accessibilityRole="button"
                                accessibilityLabel={`Zmniejsz ilość ${displayOrMissing(item.name)}`}
                                disabled={isBusy}
                                onPress={() => {
                                  void handleChangeItem(area, item.catalog_id, item.quantity - 1);
                                }}
                                style={({ pressed }) => [
                                  styles.stepButton,
                                  pressed && styles.pressed,
                                ]}>
                                <Text style={styles.stepButtonText}>-</Text>
                              </Pressable>
                              <Text style={styles.stepQty}>{item.quantity}</Text>
                              <Pressable
                                accessibilityRole="button"
                                accessibilityLabel={`Zwiększ ilość ${displayOrMissing(item.name)}`}
                                disabled={isBusy}
                                onPress={() => {
                                  void handleChangeItem(area, item.catalog_id, item.quantity + 1);
                                }}
                                style={({ pressed }) => [
                                  styles.stepButton,
                                  pressed && styles.pressed,
                                ]}>
                                <Text style={styles.stepButtonText}>+</Text>
                              </Pressable>
                            </View>
                          ) : (
                            <Text style={styles.stepQty}>{item.quantity} szt.</Text>
                          )}
                        </View>
                      );
                    })}
                  </View>
                )}

                {!summary.isConverted ? (
                  <View style={styles.addBlock}>
                    <TextField
                      label="Dodaj gatunek lub roślinę do planu"
                      value={speciesSearch}
                      onChangeText={(value) => {
                        setSpeciesSearch(value);
                        setOnlineMatches([]);
                      }}
                      placeholder="np. Neon Innesa, Kirysek, Anubias"
                    />
                    {speciesSearch.trim().length >= 2 ? (
                      <View style={styles.matchesBox}>
                        {pickerMatches.length > 0 ? (
                          pickerMatches.map((hit) => (
                            <Pressable
                              key={`${hit.area}-${hit.id}`}
                              accessibilityRole="button"
                              onPress={() => handleAddFromHit(hit)}
                              style={({ pressed }) => [
                                styles.matchRow,
                                pressed && styles.matchRowPressed,
                              ]}>
                              <View style={styles.itemMain}>
                                <Text style={styles.matchName}>{hit.name}</Text>
                                <Text style={styles.itemMeta}>
                                  {mapCatalogAreaLabel(hit.area)} | {hit.id}
                                </Text>
                              </View>
                              <Text style={styles.matchAction}>Dodaj</Text>
                            </Pressable>
                          ))
                        ) : (
                          <View style={styles.actionsStack}>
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
                  </View>
                ) : null}
              </View>

              {compatView ? (
                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Ocena zgodności planu</Text>
                  <View
                    style={[
                      styles.verdictBox,
                      {
                        backgroundColor: toneColors(compatView.verdictTone).bg,
                        borderColor: toneColors(compatView.verdictTone).border,
                      },
                    ]}>
                    <Text
                      style={[
                        styles.verdictText,
                        { color: toneColors(compatView.verdictTone).text },
                      ]}>
                      {compatView.verdictLabel}
                    </Text>
                    <Text style={styles.countsLine}>
                      Konflikty: {compatView.counts.conflict} | Ostrzeżenia:{' '}
                      {compatView.counts.warning} | Brak danych: {compatView.unknownCount}
                    </Text>
                  </View>

                  {compatView.findings.length === 0 ? (
                    <Text style={styles.mutedText}>
                      Brak uwag dla obecnej obsady i parametrów planu.
                    </Text>
                  ) : (
                    <View style={styles.findingsList}>
                      {compatView.findings.map((finding) => {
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
                            <EvidenceDisclosure evidence={finding.evidence} label="Dlaczego?" />
                          </View>
                        );
                      })}
                    </View>
                  )}
                </View>
              ) : null}

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Zarządzanie planem</Text>
                <View style={styles.actionsStack}>
                  {!summary.isConverted ? (
                    <SecondaryButton
                      label="Zamień plan w zbiornik"
                      loading={converting}
                      onPress={() => {
                        void handleConvertPlan();
                      }}
                    />
                  ) : null}
                  <DestructiveButton
                    label="Usuń plan"
                    variant="outline"
                    loading={deleting}
                    onPress={confirmDeletePlan}
                  />
                </View>
              </View>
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
    alignItems: 'baseline',
    gap: Spacing.md,
  },
  planTitle: {
    flex: 1,
    color: Colors.text,
    fontSize: 20,
    lineHeight: 26,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  planVolume: {
    color: Colors.accent,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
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
  actionsStack: {
    gap: Spacing.sm,
  },
  editBlock: {
    gap: Spacing.md,
    paddingTop: Spacing.sm,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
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
  itemsList: {
    gap: Spacing.sm,
  },
  itemRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    backgroundColor: Colors.surfaceSubtle,
  },
  itemMain: {
    flex: 1,
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    gap: 2,
  },
  itemName: {
    color: Colors.text,
    fontSize: 15,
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
    fontSize: 18,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  stepQty: {
    minWidth: 28,
    textAlign: 'center',
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  addBlock: {
    gap: Spacing.sm,
    paddingTop: Spacing.sm,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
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
    paddingVertical: Spacing.xs,
  },
  matchRowPressed: {
    backgroundColor: Colors.accentSoftBg,
  },
  matchName: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  matchAction: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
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
  countsLine: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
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
