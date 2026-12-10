import { useFocusEffect, useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import {
  ActivityIndicator,
  Pressable,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup, ProPlanCard } from '@/components/aquarium';
import {
  Banner,
  EmptyTabState,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type PlansListMeta,
  type PlanSummary,
  type TankTypeValue,
} from '@/lib/api';
import { parseVolumeLiters, TANK_TYPES } from '@/lib/aquarium';
import { mapPlanSummaryView } from '@/lib/commerce';
import { useSession } from '@/state/session';

const TANK_TYPE_OPTIONS = TANK_TYPES.map((type) => ({
  value: type,
  label: type,
}));

export default function PlansListScreen() {
  const router = useRouter();
  const { api, isAuthenticated } = useSession();

  const [plans, setPlans] = useState<PlanSummary[]>([]);
  const [meta, setMeta] = useState<PlansListMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [formOpen, setFormOpen] = useState(false);
  const [nameInput, setNameInput] = useState('');
  const [typeInput, setTypeInput] = useState<TankTypeValue>(TANK_TYPES[0]);
  const [litersInput, setLitersInput] = useState('');
  const [nameError, setNameError] = useState<string | null>(null);
  const [typeError, setTypeError] = useState<string | null>(null);
  const [litersError, setLitersError] = useState<string | null>(null);
  const [submitError, setSubmitError] = useState<string | null>(null);
  const [limitApiMessage, setLimitApiMessage] = useState<string | null>(null);
  const [successMessage, setSuccessMessage] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const loadPlans = useCallback(
    async (isRefresh = false) => {
      if (!isAuthenticated) {
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const response = await api.getPlans();
        setPlans(response.data);
        setMeta(response.meta);
        if (response.meta.can_create) {
          setLimitApiMessage(null);
        }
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
    [api, isAuthenticated]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadPlans(false);
      }
    }, [isAuthenticated, loadPlans])
  );

  const limitReached = (meta !== null && !meta.can_create) || limitApiMessage !== null;
  const shouldShowForm = !limitReached && (formOpen || (!loading && plans.length === 0));

  async function handleCreatePlan() {
    setNameError(null);
    setTypeError(null);
    setLitersError(null);
    setSubmitError(null);
    setSuccessMessage(null);

    const trimmedName = nameInput.trim();
    const litersParsed = parseVolumeLiters(litersInput);

    let hasError = false;
    if (trimmedName === '') {
      setNameError('Podaj nazwę planu.');
      hasError = true;
    } else if (trimmedName.length > 100) {
      setNameError('Nazwa planu może mieć maksymalnie 100 znaków.');
      hasError = true;
    }
    if (!litersParsed.ok) {
      setLitersError(litersParsed.error);
      hasError = true;
    }
    if (hasError || !litersParsed.ok) {
      return;
    }

    setSaving(true);
    try {
      const created = await api.createPlan({
        name: trimmedName,
        type: typeInput,
        liters: litersParsed.value,
      });
      setNameInput('');
      setLitersInput('');
      setTypeInput(TANK_TYPES[0]);
      setFormOpen(false);
      setLimitApiMessage(null);
      setSuccessMessage(`Utworzono plan „${created.name}”.`);
      await loadPlans(false);
      router.push({
        pathname: '/plans/[id]',
        params: { id: String(created.id) },
      } as Href);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 403 && error.code === 'plan_limit') {
          setLimitApiMessage(error.message);
          setFormOpen(false);
          setMeta((prev) => (prev ? { ...prev, can_create: false } : prev));
        } else if (error.status === 422) {
          setNameError(error.fieldErrors.name?.[0] ?? null);
          setTypeError(error.fieldErrors.type?.[0] ?? null);
          setLitersError(error.fieldErrors.liters?.[0] ?? error.fieldErrors.size_band?.[0] ?? null);
          if (
            !error.fieldErrors.name &&
            !error.fieldErrors.type &&
            !error.fieldErrors.liters &&
            !error.fieldErrors.size_band
          ) {
            setSubmitError(error.message);
          }
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setSubmitError(error.message);
        }
      } else {
        setSubmitError('Brak połączenia');
      }
    } finally {
      setSaving(false);
    }
  }

  return (
    <ScrollView
      contentContainerStyle={styles.content}
      keyboardShouldPersistTaps="handled"
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            void loadPlans(true);
          }}
          tintColor={Colors.accent}
        />
      }>
      <View style={styles.container}>
        {loadError ? <Banner variant="error" message={loadError} /> : null}
        {successMessage ? <Banner variant="success" message={successMessage} /> : null}

        {loading && plans.length === 0 ? (
          <View style={styles.loadingCard}>
            <ActivityIndicator size="small" color={Colors.accent} />
            <Text style={styles.mutedText}>Wczytywanie planów akwarium…</Text>
          </View>
        ) : null}

        {!loading && plans.length === 0 ? (
          <EmptyTabState
            title="Zaplanuj nowe akwarium"
            description="Utwórz szkic planu, dodaj obsadę i sprawdź zgodność z dowodem z bazy wiedzy, zanim kupisz pierwsze ryby i rośliny."
          />
        ) : null}

        {plans.map((plan) => {
          const view = mapPlanSummaryView(plan);
          return (
            <Pressable
              key={plan.id}
              accessibilityRole="button"
              accessibilityLabel={`Otwórz plan ${view.name}`}
              onPress={() =>
                router.push({
                  pathname: '/plans/[id]',
                  params: { id: String(plan.id) },
                } as Href)
              }
              style={({ pressed }) => [styles.planCard, pressed && styles.planCardPressed]}>
              <View style={styles.planHeader}>
                <Text style={styles.planName}>{view.name}</Text>
                <Text style={styles.planVolume}>{view.volumeLabel}</Text>
              </View>

              <Text style={styles.planMeta}>
                {view.typeLabel} | {view.sizeBandLabel}
              </Text>

              <View style={styles.planFooter}>
                <View style={[styles.stateBadge, view.isConverted && styles.stateBadgeConverted]}>
                  <Text
                    style={[
                      styles.stateBadgeText,
                      view.isConverted && styles.stateBadgeTextConverted,
                    ]}>
                    {view.stateLabel}
                  </Text>
                </View>
                <Text style={styles.itemsCount}>Pozycje: {view.itemsCount}</Text>
              </View>
            </Pressable>
          );
        })}

        {shouldShowForm ? (
          <View style={styles.card}>
            <Text style={styles.sectionTitle}>
              {plans.length === 0 ? 'Nowy plan akwarium' : 'Utwórz nowy plan'}
            </Text>

            {submitError ? <Banner variant="error" message={submitError} /> : null}

            <TextField
              label="Nazwa planu"
              value={nameInput}
              onChangeText={(value) => {
                setNameInput(value);
                if (nameError) {
                  setNameError(null);
                }
              }}
              placeholder="np. Roślinne 112 l"
              error={nameError}
            />

            <View style={styles.fieldBlock}>
              <Text style={styles.fieldLabel}>Typ akwarium</Text>
              <ChoiceChipGroup
                options={TANK_TYPE_OPTIONS}
                selected={typeInput}
                onSelect={(value) => {
                  setTypeInput(value);
                  if (typeError) {
                    setTypeError(null);
                  }
                }}
              />
              {typeError ? <Text style={styles.inlineError}>{typeError}</Text> : null}
            </View>

            <TextField
              label="Litraż (l)"
              value={litersInput}
              onChangeText={(value) => {
                setLitersInput(value);
                if (litersError) {
                  setLitersError(null);
                }
              }}
              placeholder="np. 112"
              keyboardType="number-pad"
              error={litersError}
            />

            <View style={styles.stackActions}>
              <PrimaryButton
                label="Utwórz plan"
                loading={saving}
                onPress={() => {
                  void handleCreatePlan();
                }}
              />
              {plans.length > 0 ? (
                <SecondaryButton
                  label="Anuluj"
                  onPress={() => {
                    setFormOpen(false);
                    setSubmitError(null);
                    setNameError(null);
                    setTypeError(null);
                    setLitersError(null);
                  }}
                />
              ) : null}
            </View>
          </View>
        ) : null}

        {!shouldShowForm && !limitReached && !loading ? (
          <PrimaryButton
            label="Nowy plan"
            onPress={() => {
              setSuccessMessage(null);
              setSubmitError(null);
              setFormOpen(true);
            }}
          />
        ) : null}

        {limitReached ? (
          <View style={styles.limitSection}>
            {limitApiMessage ? <Banner variant="warning" message={limitApiMessage} /> : null}
            <ProPlanCard
              title="Więcej planów w planie Pro"
              description={
                meta?.plan_limit !== null && meta?.plan_limit !== undefined
                  ? `Osiągnięto limit aktywnych szkiców planu (${meta.plan_limit}) w Twoim planie. Plan Pro daje nieograniczoną liczbę szkiców planów akwarium.`
                  : 'Osiągnięto limit aktywnych szkiców planu dla bieżącego planu. Plan Pro daje nieograniczoną liczbę szkiców planów akwarium.'
              }
            />
          </View>
        ) : null}

        {meta && meta.plan_limit !== null ? (
          <Text style={styles.limitFootNote}>
            Aktywne szkice: {meta.draft_count} / {meta.plan_limit}
          </Text>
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
  planCard: {
    minHeight: TouchTarget.min,
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.sm,
  },
  planCardPressed: {
    backgroundColor: Colors.surfaceSubtle,
  },
  planHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.md,
  },
  planName: {
    flex: 1,
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  planVolume: {
    color: Colors.accent,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  planMeta: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  planFooter: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  stateBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 3,
    paddingHorizontal: Spacing.sm,
  },
  stateBadgeConverted: {
    backgroundColor: Colors.successBg,
    borderColor: Colors.successBorder,
  },
  stateBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  stateBadgeTextConverted: {
    color: Colors.success,
  },
  itemsCount: {
    color: Colors.textMuted,
    fontSize: 13,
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
  fieldBlock: {
    gap: Spacing.xs,
  },
  fieldLabel: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  inlineError: {
    color: Colors.danger,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  stackActions: {
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  limitSection: {
    gap: Spacing.md,
  },
  limitFootNote: {
    color: Colors.textMuted,
    fontSize: 13,
    textAlign: 'center',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
});
