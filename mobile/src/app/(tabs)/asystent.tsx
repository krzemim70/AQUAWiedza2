import { useFocusEffect, useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import {
  Banner,
  GuestAccountCard,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type AssistantParseData,
  type TankSummary,
} from '@/lib/api';
import {
  ASSISTANT_EXAMPLE_PROMPTS,
  mapAssistantParseView,
  type AssistantActionTarget,
} from '@/lib/assistant';
import { mapBundleVariantLabel, mapCatalogAreaLabel } from '@/lib/knowledgeBundle';
import { useSession } from '@/state/session';

export default function AsystentScreen() {
  const router = useRouter();
  const { api, isGuest, isAuthenticated, kbBundle, kbSyncing, syncKnowledgeBundle } = useSession();

  const [question, setQuestion] = useState('');
  const [parsing, setParsing] = useState(false);
  const [parseError, setParseError] = useState<string | null>(null);
  const [parseResult, setParseResult] = useState<AssistantParseData | null>(null);
  const [tanks, setTanks] = useState<TankSummary[]>([]);

  useFocusEffect(
    useCallback(() => {
      if (!isAuthenticated) {
        setTanks([]);
        return;
      }
      let cancelled = false;
      void (async () => {
        try {
          const response = await api.getTanks();
          if (!cancelled) {
            setTanks(response.data);
          }
        } catch {
          // Brak listy zbiorników nie blokuje działania parsera.
        }
      })();
      return () => {
        cancelled = true;
      };
    }, [api, isAuthenticated])
  );

  async function runParse(rawText: string) {
    const trimmed = rawText.trim();
    if (trimmed === '') {
      setParseError('Wpisz pytanie do przetworzenia.');
      return;
    }

    setParseError(null);
    setParsing(true);
    try {
      const data = await api.parseAssistant(trimmed);
      setParseResult(data);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          setParseError(error.fieldErrors.text?.[0] ?? error.message);
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setParseError(error.message);
        }
      } else {
        setParseError('Brak połączenia. Parser wymaga połączenia z API.');
      }
    } finally {
      setParsing(false);
    }
  }

  function handleNavigateAction(action: AssistantActionTarget) {
    if (action.kind === 'measure') {
      router.push({
        pathname: '/tank/[id]/measure',
        params: action.params,
      } as Href);
      return;
    }
    if (action.kind === 'tanks') {
      router.push('/(tabs)/zbiorniki');
      return;
    }
    if (action.kind === 'calculator') {
      router.push({
        pathname: '/calculators',
        params: action.params,
      } as Href);
      return;
    }
    if (action.kind === 'advisor') {
      router.push({
        pathname: '/advisor',
        params: action.params,
      } as Href);
      return;
    }
    if (action.kind === 'catalog_record') {
      router.push({
        pathname: '/catalog/[area]/[id]',
        params: { area: action.area, id: action.id },
      } as Href);
      return;
    }
    if (action.kind === 'catalog_search') {
      router.push({
        pathname: '/catalog',
        params: action.params,
      } as Href);
      return;
    }
    if (action.kind === 'scanner') {
      router.push({
        pathname: '/scanner',
        params: action.params,
      } as Href);
      return;
    }
    if (action.kind === 'supplies') {
      router.push('/(tabs)/zapasy');
    }
  }

  const parsedView = parseResult ? mapAssistantParseView(parseResult, tanks) : null;

  return (
    <KeyboardAvoidingView
      style={styles.flex}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        <View style={styles.container}>
          {isGuest ? (
            <>
              <GuestAccountCard
                onRegister={() => router.push('/(auth)/register')}
                onLogin={() => router.push('/(auth)/login')}
              />

              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Asystent tekstowy</Text>
                <Text style={styles.mutedText}>
                  Asystent tekstowy i Doradca obsady są dostępne po założeniu bezpłatnego konta
                  Free. Jako gość możesz już teraz korzystać z Katalogu offline i Kalkulatorów.
                </Text>
              </View>
            </>
          ) : (
            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Asystent tekstowy</Text>
              <Text style={styles.mutedText}>
                Wpisz zadanie po polsku (np. pomiar, kalkulator, zgodność gatunków lub szukanie w
                katalogu). Parser rozpozna intencję i przeniesie Cię do właściwego ekranu.
              </Text>

              {parseError ? <Banner variant="error" message={parseError} /> : null}

              <TextField
                label="Twoje pytanie"
                value={question}
                onChangeText={(value) => {
                  setQuestion(value);
                  if (parseError) {
                    setParseError(null);
                  }
                }}
                placeholder="np. Policz CO2 dla KH 5 i pH 6,8"
                returnKeyType="send"
                onSubmitEditing={() => {
                  void runParse(question);
                }}
              />

              <PrimaryButton
                label="Zapytaj Asystenta"
                loading={parsing}
                onPress={() => {
                  void runParse(question);
                }}
              />

              <View style={styles.examplesBlock}>
                <Text style={styles.subLabel}>Przykładowe pytania</Text>
                <View style={styles.examplesList}>
                  {ASSISTANT_EXAMPLE_PROMPTS.map((example) => (
                    <Pressable
                      key={example}
                      accessibilityRole="button"
                      onPress={() => {
                        setQuestion(example);
                        void runParse(example);
                      }}
                      style={({ pressed }) => [styles.exampleChip, pressed && styles.pressed]}>
                      <Text style={styles.exampleChipText}>{example}</Text>
                    </Pressable>
                  ))}
                </View>
              </View>
            </View>
          )}

          {parsedView ? (
            <View style={styles.card}>
              <View style={styles.intentHeader}>
                <Text style={styles.eyebrow}>Zrozumiana intencja</Text>
                <View style={styles.intentBadge}>
                  <Text style={styles.intentBadgeText}>{parsedView.intentLabel}</Text>
                </View>
              </View>

              <Text style={styles.summaryText}>{parsedView.summary}</Text>

              {parsedView.notice ? (
                <Banner
                  variant={parsedView.isBlocked ? 'warning' : 'info'}
                  message={parsedView.notice}
                />
              ) : null}

              {parsedView.params.length > 0 ? (
                <View style={styles.paramsGrid}>
                  {parsedView.params.map((chip, idx) => (
                    <View key={`${chip.label}-${idx}`} style={styles.paramTile}>
                      <Text style={styles.paramLabel}>{chip.label}</Text>
                      <Text style={styles.paramValue}>{chip.value}</Text>
                    </View>
                  ))}
                </View>
              ) : null}

              {parsedView.ambiguities.length > 0 ? (
                <View style={styles.ambiguitiesBlock}>
                  <Text style={styles.subLabel}>Do doprecyzowania</Text>
                  {parsedView.ambiguities.map((amb, idx) => (
                    <View key={`${amb.code}-${idx}`} style={styles.ambiguityCard}>
                      <Text style={styles.ambiguityText}>{amb.message}</Text>
                      {amb.options && amb.options.length > 0 ? (
                        <View style={styles.optionsRow}>
                          {amb.options.map((opt) => (
                            <Pressable
                              key={opt}
                              accessibilityRole="button"
                              onPress={() => {
                                const nextQuestion = `${question.trim()} ${opt}`.trim();
                                setQuestion(nextQuestion);
                                void runParse(nextQuestion);
                              }}
                              style={({ pressed }) => [
                                styles.optionChip,
                                pressed && styles.pressed,
                              ]}>
                              <Text style={styles.optionChipText}>{opt}</Text>
                            </Pressable>
                          ))}
                        </View>
                      ) : null}
                    </View>
                  ))}
                </View>
              ) : null}

              {parsedView.matchedRecords.length > 0 ? (
                <View style={styles.recordsBlock}>
                  <Text style={styles.subLabel}>Dopasowane rekordy z katalogu</Text>
                  {parsedView.matchedRecords.map((rec) => (
                    <Pressable
                      key={`${rec.area}-${rec.id}`}
                      accessibilityRole="button"
                      onPress={() =>
                        router.push({
                          pathname: '/catalog/[area]/[id]',
                          params: { area: rec.area, id: rec.id },
                        } as Href)
                      }
                      style={({ pressed }) => [
                        styles.matchedRecordRow,
                        pressed && styles.matchedRecordRowPressed,
                      ]}>
                      <View style={styles.matchedRecordMain}>
                        <Text style={styles.matchedRecordName}>{rec.name}</Text>
                        <Text style={styles.matchedRecordMeta}>
                          {mapCatalogAreaLabel(rec.area)} | {rec.id}
                        </Text>
                      </View>
                      <Text style={styles.matchedRecordLink}>Karta</Text>
                    </Pressable>
                  ))}
                </View>
              ) : null}

              {parsedView.primaryAction.kind !== 'none' && parsedView.primaryAction.label ? (
                <View style={styles.actionsStack}>
                  <SecondaryButton
                    label={parsedView.primaryAction.label}
                    onPress={() => handleNavigateAction(parsedView.primaryAction)}
                  />
                  {parsedView.secondaryActions.map((secondary, idx) =>
                    secondary.kind !== 'none' && secondary.label ? (
                      <SecondaryButton
                        key={`sec-${idx}`}
                        label={secondary.label}
                        onPress={() => handleNavigateAction(secondary)}
                      />
                    ) : null
                  )}
                </View>
              ) : null}
            </View>
          ) : null}

          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Narzędzia i baza wiedzy</Text>
            <View style={styles.actionsStack}>
              <SecondaryButton
                label="Katalog gatunków, roślin i produktów"
                onPress={() => router.push('/catalog' as Href)}
              />
              <SecondaryButton
                label="Kalkulatory (objętość, obsada, dawkowanie, CO2)"
                onPress={() => router.push('/calculators' as Href)}
              />
              <SecondaryButton
                label={isGuest ? 'Doradca obsady (wymaga konta)' : 'Doradca obsady'}
                onPress={() => router.push('/advisor' as Href)}
              />
              {!isGuest ? (
                <SecondaryButton
                  label="Plany akwarium"
                  onPress={() => router.push('/plans' as Href)}
                />
              ) : null}
            </View>

            <View style={styles.bundleRow}>
              <Text style={styles.bundleText}>
                {kbBundle
                  ? `Paczka wiedzy offline: ${mapBundleVariantLabel(kbBundle.meta.variant)}`
                  : kbSyncing
                    ? 'Pobieranie paczki wiedzy offline…'
                    : 'Paczka wiedzy offline: brak danych lokalnych'}
              </Text>
              {kbSyncing ? (
                <ActivityIndicator size="small" color={Colors.accent} />
              ) : (
                <Pressable
                  accessibilityRole="button"
                  onPress={() => {
                    void syncKnowledgeBundle();
                  }}
                  style={({ pressed }) => [styles.syncTap, pressed && styles.pressed]}>
                  <Text style={styles.syncTapText}>Odśwież</Text>
                </Pressable>
              )}
            </View>
          </View>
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
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  subLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  examplesBlock: {
    gap: Spacing.xs,
  },
  examplesList: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  exampleChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
  },
  exampleChipText: {
    color: Colors.text,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  intentHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  eyebrow: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  intentBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 4,
    paddingHorizontal: Spacing.sm,
  },
  intentBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  summaryText: {
    color: Colors.text,
    fontSize: 16,
    lineHeight: 23,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  paramsGrid: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  paramTile: {
    minWidth: 112,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    paddingVertical: Spacing.sm,
    paddingHorizontal: Spacing.md,
    gap: 2,
  },
  paramLabel: {
    color: Colors.textMuted,
    fontSize: 12,
    fontFamily: FontFamily,
  },
  paramValue: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  ambiguitiesBlock: {
    gap: Spacing.sm,
  },
  ambiguityCard: {
    backgroundColor: Colors.warningBg,
    borderWidth: 1,
    borderColor: Colors.warningBorder,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  ambiguityText: {
    color: Colors.warning,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  optionsRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  optionChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    borderRadius: Radius.control,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.warningBorder,
  },
  optionChipText: {
    color: Colors.text,
    fontSize: 13,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  recordsBlock: {
    gap: Spacing.xs,
  },
  matchedRecordRow: {
    minHeight: TouchTarget.min,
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
  matchedRecordRowPressed: {
    backgroundColor: Colors.accentSoftBg,
  },
  matchedRecordMain: {
    flex: 1,
    gap: 2,
  },
  matchedRecordName: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  matchedRecordMeta: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  matchedRecordLink: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  actionsStack: {
    gap: Spacing.sm,
  },
  bundleRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    paddingTop: Spacing.sm,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  bundleText: {
    flex: 1,
    color: Colors.textMuted,
    fontSize: 12,
    lineHeight: 16,
    fontFamily: FontFamily,
  },
  syncTap: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.sm,
  },
  syncTapText: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.7,
  },
});
