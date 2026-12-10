import { Stack, useLocalSearchParams, useRouter } from 'expo-router';
import { useState } from 'react';
import {
  KeyboardAvoidingView,
  Platform,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';

import { ChoiceChipGroup } from '@/components/aquarium';
import { Banner, PrimaryButton, SecondaryButton, TextField } from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import type { MeasurementMethodValue, MeasurementParamKey } from '@/lib/api';
import {
  formatDateInputLocal,
  MEASUREMENT_METHODS,
  MEASUREMENT_PARAMS,
  parseDateInputLocal,
  parsePolishDecimal,
} from '@/lib/aquarium';
import { useSession } from '@/state/session';

function createInitialValues(
  prefill?: Partial<Record<MeasurementParamKey, string>>
): Record<MeasurementParamKey, string> {
  return {
    ph: prefill?.ph ?? '',
    temp_c: prefill?.temp_c ?? '',
    kh: prefill?.kh ?? '',
    gh: prefill?.gh ?? '',
    no3: prefill?.no3 ?? '',
    po4: prefill?.po4 ?? '',
    no2: prefill?.no2 ?? '',
    nh4: prefill?.nh4 ?? '',
    ec_us_cm: prefill?.ec_us_cm ?? '',
  };
}

function readSingleParam(value?: string | string[]): string | undefined {
  return Array.isArray(value) ? value[0] : value;
}

function parsePrefillMethod(raw?: string): MeasurementMethodValue | null {
  if (raw === 'drop' || raw === 'strip' || raw === 'meter' || raw === 'sensor') {
    return raw;
  }
  return null;
}

export default function QuickMeasurementScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{
    id?: string | string[];
    method?: string | string[];
    ph?: string | string[];
    temp_c?: string | string[];
    kh?: string | string[];
    gh?: string | string[];
    no3?: string | string[];
    po4?: string | string[];
    no2?: string | string[];
    nh4?: string | string[];
    ec_us_cm?: string | string[];
  }>();
  const rawId = readSingleParam(params.id);
  const tankId = rawId ? Number.parseInt(rawId, 10) : Number.NaN;
  const isValidId = Number.isInteger(tankId) && tankId > 0;

  const { outbox, flushOutbox } = useSession();

  const [valuesText, setValuesText] = useState<Record<MeasurementParamKey, string>>(() =>
    createInitialValues({
      ph: readSingleParam(params.ph),
      temp_c: readSingleParam(params.temp_c),
      kh: readSingleParam(params.kh),
      gh: readSingleParam(params.gh),
      no3: readSingleParam(params.no3),
      po4: readSingleParam(params.po4),
      no2: readSingleParam(params.no2),
      nh4: readSingleParam(params.nh4),
      ec_us_cm: readSingleParam(params.ec_us_cm),
    })
  );
  const [fieldErrors, setFieldErrors] = useState<Partial<Record<MeasurementParamKey, string>>>({});
  const [method, setMethod] = useState<MeasurementMethodValue | null>(() =>
    parsePrefillMethod(readSingleParam(params.method))
  );
  const [measuredAtInput, setMeasuredAtInput] = useState<string>(() =>
    formatDateInputLocal(new Date())
  );
  const [measuredAtError, setMeasuredAtError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  if (!isValidId) {
    return (
      <View style={styles.centered}>
        <Banner variant="error" message="Nieprawidłowy identyfikator zbiornika." />
      </View>
    );
  }

  function handleChangeParam(key: MeasurementParamKey, nextText: string) {
    setValuesText((prev) => ({ ...prev, [key]: nextText }));
    if (fieldErrors[key]) {
      setFieldErrors((prev) => {
        const copy = { ...prev };
        delete copy[key];
        return copy;
      });
    }
    if (formError) {
      setFormError(null);
    }
  }

  function goBackWithNotice(notice: string) {
    router.dismissTo({ pathname: '/tank/[id]', params: { id: String(tankId), notice } });
  }

  async function handleSave() {
    setFormError(null);
    setMeasuredAtError(null);

    const parsedDateIso = parseDateInputLocal(measuredAtInput);
    if (!parsedDateIso) {
      setMeasuredAtError('Podaj poprawną datę w formacie RRRR-MM-DD GG:MM.');
      return;
    }

    const nextFieldErrors: Partial<Record<MeasurementParamKey, string>> = {};
    const parsedValues: Partial<Record<MeasurementParamKey, number | null>> = {};
    let filledCount = 0;

    for (const def of MEASUREMENT_PARAMS) {
      const result = parsePolishDecimal(valuesText[def.key], {
        decimals: def.decimals,
        min: 0,
        max: def.max,
      });
      if (!result.ok) {
        nextFieldErrors[def.key] = result.error;
      } else if (result.value !== null) {
        parsedValues[def.key] = result.value;
        filledCount += 1;
      }
    }

    if (Object.keys(nextFieldErrors).length > 0) {
      setFieldErrors(nextFieldErrors);
      setFormError('Popraw zaznaczone pola pomiaru.');
      return;
    }

    if (filledCount === 0) {
      setFormError('Wpisz co najmniej jeden parametr wody.');
      return;
    }

    setFieldErrors({});
    setSaving(true);
    try {
      const queuedItem = await outbox.enqueueMeasurement(tankId, {
        measuredAt: parsedDateIso,
        method,
        values: parsedValues,
      });

      await flushOutbox();

      const remainingForTank = await outbox.getItemsForTank(tankId);
      const savedEntry = remainingForTank.find(
        (entry) => entry.idempotencyKey === queuedItem.idempotencyKey
      );

      if (!savedEntry) {
        goBackWithNotice('Pomiar zapisany');
        return;
      }

      if (savedEntry.status === 'rejected') {
        setFormError(savedEntry.lastError ?? 'Serwer odrzucił dane pomiaru.');
        return;
      }

      goBackWithNotice('Pomiar czeka na wysłanie');
    } finally {
      setSaving(false);
    }
  }

  return (
    <>
      <Stack.Screen options={{ title: 'Szybki pomiar' }} />
      <KeyboardAvoidingView
        style={styles.flex}
        behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <View style={styles.container}>
            {formError ? <Banner variant="error" message={formError} /> : null}

            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Parametry wody</Text>
              <Text style={styles.mutedText}>
                Wpisz zmierzone wartości. Możesz używać przecinka lub kropki.
              </Text>

              <View style={styles.paramsGrid}>
                {MEASUREMENT_PARAMS.map((def) => {
                  const err = fieldErrors[def.key];
                  return (
                    <View key={def.key} style={styles.paramField}>
                      <Text style={styles.paramLabel}>{def.label}</Text>
                      <TextInput
                        value={valuesText[def.key]}
                        onChangeText={(text) => handleChangeParam(def.key, text)}
                        placeholder={def.placeholder}
                        placeholderTextColor={Colors.textMuted}
                        keyboardType="decimal-pad"
                        returnKeyType="next"
                        accessibilityLabel={def.label}
                        style={[styles.numericInput, err ? styles.numericInputError : null]}
                      />
                      {err ? <Text style={styles.inlineError}>{err}</Text> : null}
                    </View>
                  );
                })}
              </View>
            </View>

            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Szczegóły pomiaru</Text>

              <View style={styles.fieldBlock}>
                <Text style={styles.paramLabel}>Metoda pomiaru (opcjonalnie)</Text>
                <ChoiceChipGroup
                  options={MEASUREMENT_METHODS}
                  selected={method}
                  onSelect={(next) => setMethod((prev) => (prev === next ? null : next))}
                />
              </View>

              <TextField
                label="Data i godzina pomiaru"
                value={measuredAtInput}
                onChangeText={(value) => {
                  setMeasuredAtInput(value);
                  if (measuredAtError) {
                    setMeasuredAtError(null);
                  }
                }}
                placeholder="RRRR-MM-DD GG:MM"
                hint="Domyślnie bieżący czas urządzenia."
                autoCapitalize="none"
                error={measuredAtError}
              />

              <SecondaryButton
                label="Ustaw bieżący czas"
                onPress={() => {
                  setMeasuredAtInput(formatDateInputLocal(new Date()));
                  setMeasuredAtError(null);
                }}
              />
            </View>

            <PrimaryButton
              label="Zapisz pomiar"
              loading={saving}
              onPress={() => {
                void handleSave();
              }}
            />
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </>
  );
}

const styles = StyleSheet.create({
  flex: {
    flex: 1,
  },
  centered: {
    flex: 1,
    padding: Spacing.lg,
    justifyContent: 'center',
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
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  paramsGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.md,
  },
  paramField: {
    width: '47%',
    minWidth: 136,
    flexGrow: 1,
    gap: Spacing.xs,
  },
  paramLabel: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  numericInput: {
    minHeight: Math.max(TouchTarget.button, 52),
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    borderRadius: Radius.control,
    backgroundColor: Colors.surface,
    paddingHorizontal: Spacing.md,
    fontSize: 20,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    color: Colors.text,
    fontFamily: FontFamily,
  },
  numericInputError: {
    borderColor: Colors.danger,
  },
  inlineError: {
    color: Colors.danger,
    fontSize: 12,
    lineHeight: 16,
    fontFamily: FontFamily,
  },
  fieldBlock: {
    gap: Spacing.xs,
  },
});
