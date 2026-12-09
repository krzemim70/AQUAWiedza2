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

function createInitialValues(): Record<MeasurementParamKey, string> {
  return {
    ph: '',
    temp_c: '',
    kh: '',
    gh: '',
    no3: '',
    po4: '',
    no2: '',
    nh4: '',
    ec_us_cm: '',
  };
}

export default function QuickMeasurementScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{ id?: string | string[] }>();
  const rawId = Array.isArray(params.id) ? params.id[0] : params.id;
  const tankId = rawId ? Number.parseInt(rawId, 10) : Number.NaN;
  const isValidId = Number.isInteger(tankId) && tankId > 0;

  const { outbox, flushOutbox } = useSession();

  const [valuesText, setValuesText] = useState<Record<MeasurementParamKey, string>>(
    createInitialValues
  );
  const [fieldErrors, setFieldErrors] = useState<Partial<Record<MeasurementParamKey, string>>>({});
  const [method, setMethod] = useState<MeasurementMethodValue | null>(null);
  const [measuredAtInput, setMeasuredAtInput] = useState<string>(() =>
    formatDateInputLocal(new Date())
  );
  const [measuredAtError, setMeasuredAtError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [queuedNotice, setQueuedNotice] = useState<string | null>(null);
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
    if (queuedNotice) {
      setQueuedNotice(null);
    }
  }

  async function handleSave() {
    setFormError(null);
    setMeasuredAtError(null);
    setQueuedNotice(null);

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
        router.back();
        return;
      }

      if (savedEntry.status === 'rejected') {
        setFormError(savedEntry.lastError ?? 'Serwer odrzucił dane pomiaru.');
        return;
      }

      setValuesText(createInitialValues());
      setMeasuredAtInput(formatDateInputLocal(new Date()));
      setQueuedNotice(
        'Brak połączenia z serwerem. Pomiar zapisano w kolejce offline i zostanie wysłany automatycznie.'
      );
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
            {queuedNotice ? (
              <View style={styles.queuedBlock}>
                <Banner variant="info" message={queuedNotice} />
                <SecondaryButton label="Wróć do zbiornika" onPress={() => router.back()} />
              </View>
            ) : null}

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
  queuedBlock: {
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
