import { useLocalSearchParams, useRouter } from 'expo-router';
import { useMemo, useState } from 'react';
import {
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup } from '@/components/aquarium';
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
  ApiRequestError,
  type CalculatorName,
  type CalculatorResponseData,
} from '@/lib/api';
import {
  CALCULATOR_TABS,
  DOSAGE_UNIT_OPTIONS,
  mapCalculatorResultView,
  VOLUME_SHAPE_OPTIONS,
  type DosageUnitOption,
} from '@/lib/calculators';
import { searchLocalBundle } from '@/lib/knowledgeBundle';
import { useSession } from '@/state/session';

type StockingRow = {
  id: number;
  speciesId: string;
  speciesName: string;
  quantity: string;
  length: string;
};

function readSingleParam(value?: string | string[]): string {
  const single = Array.isArray(value) ? value[0] : value;
  return typeof single === 'string' ? single.trim() : '';
}

function parseInitialCalc(raw: string): CalculatorName {
  if (
    raw === 'volume' ||
    raw === 'stocking' ||
    raw === 'dosage' ||
    raw === 'co2' ||
    raw === 'redfield'
  ) {
    return raw;
  }
  return 'volume';
}

export default function CalculatorsScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{
    calc?: string | string[];
    length?: string | string[];
    width?: string | string[];
    height?: string | string[];
    kh?: string | string[];
    ph?: string | string[];
    no3?: string | string[];
    po4?: string | string[];
    dose?: string | string[];
    labelVolume?: string | string[];
    volume?: string | string[];
  }>();

  const { api, isGuest, kbBundle } = useSession();

  const [activeCalc, setActiveCalc] = useState<CalculatorName>(() =>
    parseInitialCalc(readSingleParam(params.calc))
  );

  // Objętość
  const [shape, setShape] = useState<'cuboid' | 'cylinder'>('cuboid');
  const [lengthInput, setLengthInput] = useState(() => readSingleParam(params.length));
  const [widthInput, setWidthInput] = useState(() => readSingleParam(params.width));
  const [heightInput, setHeightInput] = useState(() => readSingleParam(params.height));
  const [diameterInput, setDiameterInput] = useState('');
  const [deductInput, setDeductInput] = useState('');

  // Obsada cm/l
  const [stockingVolumeInput, setStockingVolumeInput] = useState(() =>
    readSingleParam(params.volume)
  );
  const [stockingRows, setStockingRows] = useState<StockingRow[]>([
    { id: 1, speciesId: '', speciesName: '', quantity: '', length: '' },
  ]);
  const [nextRowId, setNextRowId] = useState(2);
  const [pickerRowId, setPickerRowId] = useState<number | null>(null);
  const [fishQuery, setFishQuery] = useState('');

  // Dawkowanie
  const [doseInput, setDoseInput] = useState(() => readSingleParam(params.dose));
  const [labelVolumeInput, setLabelVolumeInput] = useState(() =>
    readSingleParam(params.labelVolume)
  );
  const [dosageVolumeInput, setDosageVolumeInput] = useState(() => readSingleParam(params.volume));
  const [dosageUnit, setDosageUnit] = useState<DosageUnitOption>('ml');

  // CO2
  const [khInput, setKhInput] = useState(() => readSingleParam(params.kh));
  const [phInput, setPhInput] = useState(() => readSingleParam(params.ph));
  const [otherBuffers, setOtherBuffers] = useState(false);

  // Redfield
  const [no3Input, setNo3Input] = useState(() => readSingleParam(params.no3));
  const [po4Input, setPo4Input] = useState(() => readSingleParam(params.po4));

  const [loading, setLoading] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [result, setResult] = useState<CalculatorResponseData | null>(null);

  const fishMatches = useMemo(() => {
    if (!kbBundle || fishQuery.trim().length < 2) {
      return [];
    }
    const hits = searchLocalBundle(kbBundle.payload, fishQuery, { area: 'fauna', limit: 12 }).hits;
    const fishIds = new Set(
      kbBundle.payload.fauna
        .filter((item) => (item.kind ?? '').trim() === 'Ryba')
        .map((item) => item.id)
    );
    return hits.filter((hit) => fishIds.has(hit.id)).slice(0, 6);
  }, [kbBundle, fishQuery]);

  function handleSelectCalc(next: CalculatorName) {
    setActiveCalc(next);
    setResult(null);
    setErrorMessage(null);
    setFieldErrors({});
  }

  function updateStockingRow(id: number, patch: Partial<StockingRow>) {
    setStockingRows((prev) => prev.map((row) => (row.id === id ? { ...row, ...patch } : row)));
  }

  function addStockingRow() {
    setStockingRows((prev) => [
      ...prev,
      { id: nextRowId, speciesId: '', speciesName: '', quantity: '', length: '' },
    ]);
    setNextRowId((prev) => prev + 1);
  }

  function removeStockingRow(id: number) {
    setStockingRows((prev) => (prev.length > 1 ? prev.filter((row) => row.id !== id) : prev));
    if (pickerRowId === id) {
      setPickerRowId(null);
    }
  }

  function buildPayload(): Record<string, unknown> {
    if (activeCalc === 'volume') {
      return shape === 'cylinder'
        ? {
            shape: 'cylinder',
            diameter: diameterInput.trim(),
            height: heightInput.trim(),
            deduct: deductInput.trim(),
          }
        : {
            shape: 'cuboid',
            length: lengthInput.trim(),
            width: widthInput.trim(),
            height: heightInput.trim(),
            deduct: deductInput.trim(),
          };
    }

    if (activeCalc === 'stocking') {
      return {
        volume: stockingVolumeInput.trim(),
        items: stockingRows.map((row) => ({
          species: row.speciesId,
          quantity: row.quantity.trim(),
          length: row.length.trim(),
        })),
      };
    }

    if (activeCalc === 'dosage') {
      return {
        dose: doseInput.trim(),
        label_volume: labelVolumeInput.trim(),
        volume: dosageVolumeInput.trim(),
        unit: dosageUnit,
      };
    }

    if (activeCalc === 'co2') {
      return {
        kh: khInput.trim(),
        ph: phInput.trim(),
        other_buffers: otherBuffers,
      };
    }

    return {
      no3: no3Input.trim(),
      po4: po4Input.trim(),
    };
  }

  async function handleCalculate() {
    setErrorMessage(null);
    setFieldErrors({});
    setResult(null);
    setLoading(true);

    try {
      const response = await api.calculate(activeCalc, buildPayload());
      setResult(response);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          const nextErrors: Record<string, string> = {};
          for (const [key, messages] of Object.entries(error.fieldErrors)) {
            if (messages[0]) {
              nextErrors[key] = messages[0];
            }
          }
          setFieldErrors(nextErrors);
          if (Object.keys(nextErrors).length === 0) {
            setErrorMessage(error.message);
          } else {
            const firstMsg = Object.values(nextErrors)[0];
            setErrorMessage(firstMsg ?? error.message);
          }
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setErrorMessage(error.message);
        }
      } else {
        setErrorMessage('Brak połączenia. Kalkulatory wymagają połączenia z API.');
      }
    } finally {
      setLoading(false);
    }
  }

  const resultView = result ? mapCalculatorResultView(result) : null;

  return (
    <KeyboardAvoidingView
      style={styles.flex}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        <View style={styles.container}>
          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Wybierz kalkulator</Text>
            <ChoiceChipGroup
              options={CALCULATOR_TABS}
              selected={activeCalc}
              onSelect={handleSelectCalc}
            />
          </View>

          {activeCalc === 'redfield' && isGuest ? (
            <GuestAccountCard
              onRegister={() => router.push('/(auth)/register')}
              onLogin={() => router.push('/(auth)/login')}
            />
          ) : (
            <View style={styles.card}>
              {errorMessage ? <Banner variant="error" message={errorMessage} /> : null}

              {activeCalc === 'volume' ? (
                <>
                  <Text style={styles.sectionTitle}>Objętość zbiornika</Text>
                  <ChoiceChipGroup
                    options={VOLUME_SHAPE_OPTIONS}
                    selected={shape}
                    onSelect={setShape}
                  />

                  {shape === 'cuboid' ? (
                    <>
                      <TextField
                        label="Długość (cm)"
                        value={lengthInput}
                        onChangeText={setLengthInput}
                        placeholder="np. 80"
                        keyboardType="decimal-pad"
                        error={fieldErrors.length}
                      />
                      <TextField
                        label="Szerokość (cm)"
                        value={widthInput}
                        onChangeText={setWidthInput}
                        placeholder="np. 35"
                        keyboardType="decimal-pad"
                        error={fieldErrors.width}
                      />
                    </>
                  ) : (
                    <TextField
                      label="Średnica (cm)"
                      value={diameterInput}
                      onChangeText={setDiameterInput}
                      placeholder="np. 40"
                      keyboardType="decimal-pad"
                      error={fieldErrors.diameter}
                    />
                  )}

                  <TextField
                    label="Wysokość lustra wody (cm)"
                    value={heightInput}
                    onChangeText={setHeightInput}
                    placeholder="np. 40"
                    keyboardType="decimal-pad"
                    error={fieldErrors.height}
                  />

                  <TextField
                    label="Litry do odjęcia (opcjonalnie)"
                    value={deductInput}
                    onChangeText={setDeductInput}
                    placeholder="np. 12"
                    hint="Wpisz szacowaną objętość podłoża i dekoracji, jeśli chcesz policzyć litraż po odjęciu."
                    keyboardType="decimal-pad"
                    error={fieldErrors.deduct}
                  />
                </>
              ) : null}

              {activeCalc === 'stocking' ? (
                <>
                  <Text style={styles.sectionTitle}>Wskaźnik obsady (cm/l)</Text>
                  <TextField
                    label="Litraż netto zbiornika (l)"
                    value={stockingVolumeInput}
                    onChangeText={setStockingVolumeInput}
                    placeholder="np. 100"
                    keyboardType="decimal-pad"
                    error={fieldErrors.volume}
                  />

                  {stockingRows.map((row, index) => (
                    <View key={row.id} style={styles.stockingRowCard}>
                      <View style={styles.stockingRowHeader}>
                        <Text style={styles.stockingRowTitle}>
                          Pozycja {index + 1}
                          {row.speciesName ? `: ${row.speciesName}` : ' (własna)'}
                        </Text>
                        {stockingRows.length > 1 ? (
                          <Pressable
                            accessibilityRole="button"
                            onPress={() => removeStockingRow(row.id)}
                            style={({ pressed }) => [styles.removeTap, pressed && styles.pressed]}>
                            <Text style={styles.removeTapText}>Usuń</Text>
                          </Pressable>
                        ) : null}
                      </View>

                      {kbBundle ? (
                        <View style={styles.fieldBlock}>
                          {row.speciesId ? (
                            <Pressable
                              accessibilityRole="button"
                              onPress={() =>
                                updateStockingRow(row.id, { speciesId: '', speciesName: '' })
                              }
                              style={({ pressed }) => [styles.inlineChip, pressed && styles.pressed]}>
                              <Text style={styles.inlineChipText}>
                                Wybrany gatunek: {row.speciesName} ({row.speciesId}) - wyczyść
                              </Text>
                            </Pressable>
                          ) : (
                            <Pressable
                              accessibilityRole="button"
                              onPress={() => {
                                setPickerRowId((prev) => (prev === row.id ? null : row.id));
                                setFishQuery('');
                              }}
                              style={({ pressed }) => [styles.inlineChip, pressed && styles.pressed]}>
                              <Text style={styles.inlineChipText}>
                                {pickerRowId === row.id
                                  ? 'Ukryj wybór ryby z katalogu'
                                  : 'Wybierz rybę z katalogu (opcjonalnie)'}
                              </Text>
                            </Pressable>
                          )}

                          {pickerRowId === row.id ? (
                            <View style={styles.fishPickerBox}>
                              <TextField
                                label="Szukaj ryby"
                                value={fishQuery}
                                onChangeText={setFishQuery}
                                placeholder="np. Neon Innesa"
                              />
                              {fishMatches.map((hit) => (
                                <Pressable
                                  key={hit.id}
                                  accessibilityRole="button"
                                  onPress={() => {
                                    updateStockingRow(row.id, {
                                      speciesId: hit.id,
                                      speciesName: hit.name,
                                    });
                                    setPickerRowId(null);
                                    setFishQuery('');
                                  }}
                                  style={({ pressed }) => [
                                    styles.fishMatchRow,
                                    pressed && styles.pressed,
                                  ]}>
                                  <Text style={styles.fishMatchText}>
                                    {hit.name} ({hit.id})
                                  </Text>
                                </Pressable>
                              ))}
                            </View>
                          ) : null}
                        </View>
                      ) : null}

                      <TextField
                        label="Liczba sztuk"
                        value={row.quantity}
                        onChangeText={(value) => updateStockingRow(row.id, { quantity: value })}
                        placeholder="np. 10"
                        keyboardType="number-pad"
                        error={fieldErrors[`quantity.${index}`]}
                      />

                      <TextField
                        label="Długość dorosłej ryby (cm)"
                        value={row.length}
                        onChangeText={(value) => updateStockingRow(row.id, { length: value })}
                        placeholder="np. 4"
                        keyboardType="decimal-pad"
                        error={fieldErrors[`length.${index}`]}
                      />
                    </View>
                  ))}

                  <SecondaryButton label="Dodaj pozycję" onPress={addStockingRow} />
                </>
              ) : null}

              {activeCalc === 'dosage' ? (
                <>
                  <Text style={styles.sectionTitle}>Przeliczenie dawkowania z etykiety</Text>
                  <TextField
                    label="Dawka z etykiety"
                    value={doseInput}
                    onChangeText={setDoseInput}
                    placeholder="np. 5"
                    keyboardType="decimal-pad"
                    error={fieldErrors.dose}
                  />

                  <View style={styles.fieldBlock}>
                    <Text style={styles.fieldLabel}>Jednostka</Text>
                    <ChoiceChipGroup
                      options={DOSAGE_UNIT_OPTIONS}
                      selected={dosageUnit}
                      onSelect={setDosageUnit}
                    />
                  </View>

                  <TextField
                    label="Litry z etykiety (na ile litrów)"
                    value={labelVolumeInput}
                    onChangeText={setLabelVolumeInput}
                    placeholder="np. 100"
                    keyboardType="decimal-pad"
                    error={fieldErrors.label_volume}
                  />

                  <TextField
                    label="Litraż akwarium do przeliczenia (l)"
                    value={dosageVolumeInput}
                    onChangeText={setDosageVolumeInput}
                    placeholder="np. 120"
                    keyboardType="decimal-pad"
                    error={fieldErrors.volume}
                  />
                </>
              ) : null}

              {activeCalc === 'co2' ? (
                <>
                  <Text style={styles.sectionTitle}>Przybliżenie CO2 (KH / pH)</Text>
                  <TextField
                    label="KH (°dKH)"
                    value={khInput}
                    onChangeText={setKhInput}
                    placeholder="np. 5"
                    keyboardType="decimal-pad"
                    error={fieldErrors.kh}
                  />

                  <TextField
                    label="pH"
                    value={phInput}
                    onChangeText={setPhInput}
                    placeholder="np. 6,8"
                    keyboardType="decimal-pad"
                    error={fieldErrors.ph}
                  />

                  <CheckboxField
                    checked={otherBuffers}
                    onToggle={() => setOtherBuffers((prev) => !prev)}
                    label="Woda zawiera inne bufory lub kwasy (np. torf, fosforany)"
                  />
                </>
              ) : null}

              {activeCalc === 'redfield' ? (
                <>
                  <Text style={styles.sectionTitle}>Stosunek Redfielda (N:P)</Text>
                  <TextField
                    label="NO3 (mg/l)"
                    value={no3Input}
                    onChangeText={setNo3Input}
                    placeholder="np. 10"
                    keyboardType="decimal-pad"
                    error={fieldErrors.no3}
                  />
                  <TextField
                    label="PO4 (mg/l)"
                    value={po4Input}
                    onChangeText={setPo4Input}
                    placeholder="np. 1"
                    keyboardType="decimal-pad"
                    error={fieldErrors.po4}
                  />
                </>
              ) : null}

              <PrimaryButton
                label="Oblicz"
                loading={loading}
                onPress={() => {
                  void handleCalculate();
                }}
              />
            </View>
          )}

          {resultView ? (
            <View style={styles.card}>
              <Text style={styles.eyebrow}>Wynik z API</Text>
              <Text style={styles.resultValue}>{resultView.formattedValue}</Text>

              <View style={styles.formulaBox}>
                <Text style={styles.subLabel}>Wzór</Text>
                <Text style={styles.formulaText}>{resultView.formulaName}</Text>
              </View>

              {resultView.extraRows.length > 0 ? (
                <View style={styles.extraRowsList}>
                  {resultView.extraRows.map((row) => (
                    <View key={row.label} style={styles.extraRow}>
                      <Text style={styles.extraRowLabel}>{row.label}</Text>
                      <Text style={styles.extraRowValue}>{row.value}</Text>
                    </View>
                  ))}
                </View>
              ) : null}

              {resultView.steps.length > 0 ? (
                <View style={styles.listSection}>
                  <Text style={styles.subLabel}>Kroki obliczenia</Text>
                  {resultView.steps.map((step, idx) => (
                    <Text key={`step-${idx}`} style={styles.stepText}>
                      {step}
                    </Text>
                  ))}
                </View>
              ) : null}

              {resultView.notes.length > 0 ? (
                <View style={styles.listSection}>
                  <Text style={styles.subLabel}>Uwagi i założenia</Text>
                  {resultView.notes.map((note, idx) => (
                    <Text key={`note-${idx}`} style={styles.mutedText}>
                      {note}
                    </Text>
                  ))}
                </View>
              ) : null}
            </View>
          ) : null}
        </View>
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  flex: {
    flex: 1,
  },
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
  stockingRowCard: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  stockingRowHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  stockingRowTitle: {
    flex: 1,
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  removeTap: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.sm,
  },
  removeTapText: {
    color: Colors.danger,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  inlineChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    backgroundColor: Colors.surface,
  },
  inlineChipText: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  fishPickerBox: {
    gap: Spacing.xs,
    paddingTop: Spacing.xs,
  },
  fishMatchRow: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
  },
  fishMatchText: {
    color: Colors.text,
    fontSize: 14,
    fontFamily: FontFamily,
  },
  eyebrow: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  resultValue: {
    color: Colors.text,
    fontSize: 28,
    lineHeight: 34,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  formulaBox: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  subLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  formulaText: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  extraRowsList: {
    gap: Spacing.xs,
  },
  extraRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.md,
    paddingVertical: Spacing.xs,
    borderBottomWidth: 1,
    borderBottomColor: Colors.border,
  },
  extraRowLabel: {
    color: Colors.textMuted,
    fontSize: 14,
    fontFamily: FontFamily,
  },
  extraRowValue: {
    flex: 1,
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    textAlign: 'right',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  listSection: {
    gap: Spacing.xs,
  },
  stepText: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
