import { useFocusEffect, useLocalSearchParams, useRouter, type Href } from 'expo-router';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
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
  CheckboxField,
  DestructiveButton,
  EmptyTabState,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type ReminderOccurrenceItem,
  type RemindersListMeta,
  type ReminderSuggestionItem,
  type ReminderTypeValue,
  type TankSummary,
} from '@/lib/api';
import {
  buildMonthCalendarGrid,
  filterOccurrencesForDay,
  formatMonthTitlePl,
  getCurrentMonthKey,
  getMonthDateRange,
  mapReminderOccurrenceView,
  mapReminderSuggestionView,
  REMINDER_TYPE_OPTIONS,
  shiftMonth,
  validateReminderFormInput,
  WEEKDAY_SHORT_PL,
  type MonthKey,
} from '@/lib/calendar';
import type { ReminderCompleteOutboxItem } from '@/lib/outbox';
import { formatDateTimePl } from '@/lib/plan';
import { addDaysDateIso, formatDateOnlyIso, formatDateOnlyPl } from '@/lib/supplies';
import { useSession } from '@/state/session';

const ALL_TANKS_FILTER = 0;

type ViewMode = 'month' | 'list';

const VIEW_MODE_OPTIONS: readonly { value: ViewMode; label: string }[] = [
  { value: 'month', label: 'Miesiąc' },
  { value: 'list', label: 'Lista' },
] as const;

function readSingleParam(value?: string | string[]): string | undefined {
  return Array.isArray(value) ? value[0] : value;
}

export default function CalendarScreen() {
  const router = useRouter();
  const params = useLocalSearchParams<{
    tankId?: string | string[];
  }>();
  const rawTankId = readSingleParam(params.tankId);
  const parsedParamTankId = rawTankId ? Number.parseInt(rawTankId, 10) : Number.NaN;
  const initialTankFilter =
    Number.isInteger(parsedParamTankId) && parsedParamTankId > 0
      ? parsedParamTankId
      : ALL_TANKS_FILTER;

  const {
    api,
    outbox,
    outboxRevision,
    flushOutbox,
    isAuthenticated,
    showLimitNotice,
    registerPushForFirstReminder,
  } = useSession();

  const todayIso = useMemo(() => formatDateOnlyIso(new Date()), []);
  const [monthKey, setMonthKey] = useState<MonthKey>(() => getCurrentMonthKey());
  const [viewMode, setViewMode] = useState<ViewMode>('month');
  const [selectedTankFilter, setSelectedTankFilter] = useState<number>(initialTankFilter);
  const [selectedDateIso, setSelectedDateIso] = useState<string | null>(null);
  const [includeCompleted, setIncludeCompleted] = useState(false);

  const [tanks, setTanks] = useState<TankSummary[]>([]);
  const [occurrences, setOccurrences] = useState<ReminderOccurrenceItem[]>([]);
  const [meta, setMeta] = useState<RemindersListMeta | null>(null);
  const [outboxItems, setOutboxItems] = useState<ReminderCompleteOutboxItem[]>([]);

  const [suggestions, setSuggestions] = useState<ReminderSuggestionItem[]>([]);
  const [suggestionsLoading, setSuggestionsLoading] = useState(false);
  const [suggestionsLockedMessage, setSuggestionsLockedMessage] = useState<string | null>(null);
  const [suggestionsError, setSuggestionsError] = useState<string | null>(null);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionNotice, setActionNotice] = useState<{
    variant: 'success' | 'info' | 'error' | 'warning';
    message: string;
  } | null>(null);

  const [flushing, setFlushing] = useState(false);
  const [busyOccurrenceId, setBusyOccurrenceId] = useState<number | null>(null);
  const [confirmDeleteReminderId, setConfirmDeleteReminderId] = useState<number | null>(null);
  const [deletingReminderId, setDeletingReminderId] = useState<number | null>(null);

  // Formularz dodawania / edycji przypomnienia
  const [formOpen, setFormOpen] = useState(false);
  const [editingReminderId, setEditingReminderId] = useState<number | null>(null);
  const [editingVersion, setEditingVersion] = useState<number | null>(null);
  const [formTankId, setFormTankId] = useState<number | null>(
    initialTankFilter !== ALL_TANKS_FILTER ? initialTankFilter : null
  );
  const [formType, setFormType] = useState<ReminderTypeValue>('water_test');
  const [formLabel, setFormLabel] = useState('');
  const [formDueOn, setFormDueOn] = useState('');
  const [formIntervalDays, setFormIntervalDays] = useState('');
  const [formErrors, setFormErrors] = useState<
    Partial<Record<'tank_id' | 'type' | 'label' | 'due_on' | 'interval_days', string>>
  >({});
  const [formSubmitError, setFormSubmitError] = useState<string | null>(null);
  const [savingForm, setSavingForm] = useState(false);

  const tankNameById = useMemo(() => {
    const map: Record<number, string> = {};
    for (const tank of tanks) {
      map[tank.id] = tank.name;
    }
    return map;
  }, [tanks]);

  const activeSuggestionTankId =
    selectedTankFilter !== ALL_TANKS_FILTER ? selectedTankFilter : (tanks[0]?.id ?? null);

  const loadOutbox = useCallback(async () => {
    const items = await outbox.getReminderCompleteItems();
    setOutboxItems(items);
  }, [outbox]);

  const loadSuggestions = useCallback(
    async (tankId: number | null) => {
      if (!isAuthenticated || !tankId) {
        setSuggestions([]);
        setSuggestionsLockedMessage(null);
        setSuggestionsError(null);
        return;
      }

      setSuggestionsLoading(true);
      setSuggestionsError(null);
      try {
        const list = await api.getReminderSuggestions(tankId, { skipLimitHandler: true });
        setSuggestions(list);
        setSuggestionsLockedMessage(null);
      } catch (error) {
        if (error instanceof ApiRequestError) {
          if (error.status === 403) {
            setSuggestions([]);
            setSuggestionsLockedMessage(error.message);
          } else if (error.status !== 401 && error.code !== 'consents_required') {
            setSuggestionsError(error.message);
          }
        } else {
          setSuggestionsError('Brak połączenia');
        }
      } finally {
        setSuggestionsLoading(false);
      }
    },
    [api, isAuthenticated]
  );

  const loadCalendar = useCallback(
    async (isRefresh = false) => {
      if (!isAuthenticated) {
        setLoading(false);
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      const range = getMonthDateRange(monthKey);
      const tankFilterParam =
        selectedTankFilter !== ALL_TANKS_FILTER ? selectedTankFilter : null;

      try {
        const [tanksRes, remindersRes] = await Promise.all([
          api.getTanks(),
          api.getReminders({
            tankId: tankFilterParam,
            from: range.from,
            to: range.to,
            includeCompleted,
          }),
        ]);

        setTanks(tanksRes.data);
        setOccurrences(remindersRes.data);
        setMeta(remindersRes.meta);

        const nextSuggestionTankId =
          tankFilterParam ?? (tanksRes.data[0]?.id ?? null);
        void loadSuggestions(nextSuggestionTankId);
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
    [api, includeCompleted, isAuthenticated, loadSuggestions, monthKey, selectedTankFilter]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated) {
        void loadCalendar(false);
        void loadOutbox();
      }
    }, [isAuthenticated, loadCalendar, loadOutbox])
  );

  const hadPendingRef = useRef(false);
  useEffect(() => {
    if (!isAuthenticated) {
      return;
    }
    void (async () => {
      await loadOutbox();
      const pendingCount = await outbox.getPendingReminderCompleteCount();
      if (hadPendingRef.current && pendingCount === 0) {
        void loadCalendar(true);
      }
      hadPendingRef.current = pendingCount > 0;
    })();
  }, [isAuthenticated, outboxRevision, loadOutbox, outbox, loadCalendar]);

  function openCreateForm(prefillType?: ReminderTypeValue, prefillTankId?: number | null) {
    setActionNotice(null);
    setFormErrors({});
    setFormSubmitError(null);

    const chosenTankId =
      prefillTankId ??
      (selectedTankFilter !== ALL_TANKS_FILTER ? selectedTankFilter : (tanks[0]?.id ?? null));
    const chosenTank = tanks.find((t) => t.id === chosenTankId) ?? null;

    if (chosenTank?.read_only) {
      showLimitNotice({
        code: 'tank_read_only',
        message:
          chosenTank.read_only_message ??
          'Ten zbiornik jest tylko do odczytu na koncie Free.',
        readOnly: true,
      });
      return;
    }

    setEditingReminderId(null);
    setEditingVersion(null);
    setFormTankId(chosenTankId);
    setFormType(prefillType ?? 'water_test');
    setFormLabel('');
    setFormDueOn(selectedDateIso ?? '');
    setFormIntervalDays('');
    setFormOpen(true);
  }

  function openEditForm(occ: ReminderOccurrenceItem) {
    if (occ.read_only) {
      showLimitNotice({
        code: 'reminder_read_only',
        message:
          occ.read_only_message ??
          'To przypomnienie jest tylko do odczytu na koncie Free.',
        readOnly: true,
      });
      return;
    }

    setActionNotice(null);
    setFormErrors({});
    setFormSubmitError(null);
    setEditingReminderId(occ.reminder_id);
    setEditingVersion(occ.version);
    setFormTankId(occ.tank_id);
    const validType = REMINDER_TYPE_OPTIONS.some((opt) => opt.value === occ.type)
      ? (occ.type as ReminderTypeValue)
      : 'other';
    setFormType(validType);
    setFormLabel(occ.label ?? '');
    setFormDueOn(occ.due_on);
    setFormIntervalDays(occ.interval_days !== null ? String(occ.interval_days) : '');
    setFormOpen(true);
  }

  function closeForm() {
    setFormOpen(false);
    setEditingReminderId(null);
    setEditingVersion(null);
    setFormErrors({});
    setFormSubmitError(null);
  }

  async function handleSaveForm() {
    setFormErrors({});
    setFormSubmitError(null);

    const validation = validateReminderFormInput({
      tankId: formTankId,
      type: formType,
      label: formLabel,
      dueOn: formDueOn,
      intervalDays: formIntervalDays,
    });

    if (!validation.ok) {
      setFormErrors(validation.errors);
      return;
    }

    setSavingForm(true);
    try {
      if (editingReminderId !== null) {
        await api.updateReminder(editingReminderId, {
          type: validation.value.type,
          label: validation.value.label,
          due_on: validation.value.due_on,
          interval_days: validation.value.interval_days,
          version: editingVersion ?? undefined,
        });
        closeForm();
        setActionNotice({
          variant: 'success',
          message: 'Zapisano zmiany w przypomnieniu.',
        });
        await loadCalendar(true);
        return;
      }

      await api.createReminder({
        tank_id: validation.value.tank_id,
        type: validation.value.type,
        label: validation.value.label,
        due_on: validation.value.due_on,
        interval_days: validation.value.interval_days,
      });

      closeForm();

      // Prośba o zgodę na powiadomienia push dopiero przy ustawianiu pierwszego przypomnienia.
      const pushResult = await registerPushForFirstReminder();
      if (pushResult.status === 'registered') {
        try {
          await api.updateNotificationPreferences({
            categories: { reminders: { push: true } },
          });
        } catch {
          // Zapis preferencji push można zawsze zmienić na ekranie Preferencji powiadomień.
        }
        setActionNotice({
          variant: 'success',
          message: 'Dodano przypomnienie i włączono powiadomienia push na tym urządzeniu.',
        });
      } else {
        setActionNotice({
          variant: 'success',
          message: 'Dodano przypomnienie.',
        });
      }

      await loadCalendar(true);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          setFormErrors({
            tank_id: error.fieldErrors.tank_id?.[0],
            type: error.fieldErrors.type?.[0],
            label: error.fieldErrors.label?.[0],
            due_on: error.fieldErrors.due_on?.[0],
            interval_days: error.fieldErrors.interval_days?.[0],
          });
          if (Object.keys(error.fieldErrors).length === 0) {
            setFormSubmitError(error.message);
          }
        } else if (error.status === 403) {
          // Limit Free lub tryb tylko do odczytu otwiera wspólne okno LimitSheet.
          setFormSubmitError(error.message);
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setFormSubmitError(error.message);
        }
      } else {
        setFormSubmitError('Brak połączenia');
      }
    } finally {
      setSavingForm(false);
    }
  }

  async function handleCompleteOccurrence(occ: ReminderOccurrenceItem, title: string) {
    if (occ.read_only) {
      showLimitNotice({
        code: 'reminder_read_only',
        message:
          occ.read_only_message ??
          'To przypomnienie jest tylko do odczytu na koncie Free.',
        readOnly: true,
      });
      return;
    }

    setActionNotice(null);
    setBusyOccurrenceId(occ.id);
    try {
      const queued = await outbox.enqueueReminderComplete(
        occ.id,
        occ.reminder_id,
        occ.tank_id,
        {
          dueOn: occ.due_on,
          reminderTitle: title,
        }
      );

      await flushOutbox();
      const remaining = await outbox.getReminderCompleteItems();
      const entry = remaining.find((item) => item.idempotencyKey === queued.idempotencyKey);

      if (!entry) {
        setActionNotice({
          variant: 'success',
          message: 'Oznaczono przypomnienie jako zrobione.',
        });
        await loadCalendar(true);
        return;
      }

      if (entry.status === 'rejected') {
        setActionNotice({
          variant: 'error',
          message: entry.lastError ?? 'Serwer odrzucił oznaczenie wykonania.',
        });
        return;
      }

      setActionNotice({
        variant: 'info',
        message: 'Oznaczenie wykonania zapisano lokalnie. Czeka na wysłanie po odzyskaniu sieci.',
      });
    } catch (error) {
      setActionNotice({
        variant: 'error',
        message: error instanceof Error ? error.message : 'Nie udało się zapisać wykonania.',
      });
    } finally {
      setBusyOccurrenceId(null);
    }
  }

  async function handleDeleteReminder(reminderId: number) {
    setActionNotice(null);
    setDeletingReminderId(reminderId);
    try {
      await api.deleteReminder(reminderId);
      setConfirmDeleteReminderId(null);
      setActionNotice({
        variant: 'success',
        message: 'Usunięto przypomnienie.',
      });
      await loadCalendar(true);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          setActionNotice({ variant: 'error', message: error.message });
        }
      } else {
        setActionNotice({ variant: 'error', message: 'Brak połączenia' });
      }
    } finally {
      setDeletingReminderId(null);
    }
  }

  async function handleManualFlush() {
    setFlushing(true);
    try {
      const result = await flushOutbox();
      await loadOutbox();
      if (result.sent > 0) {
        await loadCalendar(true);
      }
    } finally {
      setFlushing(false);
    }
  }

  const pendingOutbox = outboxItems.filter((item) => item.status === 'pending');
  const rejectedOutbox = outboxItems.filter((item) => item.status === 'rejected');
  const pendingOccurrenceIds = useMemo(() => {
    const set = new Set<number>();
    for (const item of pendingOutbox) {
      set.add(item.occurrenceId);
    }
    return set;
  }, [pendingOutbox]);

  const calendarGrid = useMemo(
    () => buildMonthCalendarGrid(monthKey, occurrences, todayIso),
    [monthKey, occurrences, todayIso]
  );

  const displayedOccurrences = useMemo(() => {
    const base =
      viewMode === 'month' ? filterOccurrencesForDay(occurrences, selectedDateIso) : occurrences;
    return base.map((occ) =>
      mapReminderOccurrenceView(occ, {
        tankName: tankNameById[occ.tank_id] ?? null,
        todayIso,
      })
    );
  }, [occurrences, selectedDateIso, tankNameById, todayIso, viewMode]);

  const tankFilterOptions = useMemo(
    () => [
      { value: ALL_TANKS_FILTER, label: 'Wszystkie' },
      ...tanks.map((tank) => ({ value: tank.id, label: tank.name })),
    ],
    [tanks]
  );

  const formTankOptions = useMemo(
    () => tanks.map((tank) => ({ value: tank.id, label: tank.name })),
    [tanks]
  );

  const mappedSuggestions = useMemo(
    () => suggestions.map(mapReminderSuggestionView),
    [suggestions]
  );

  return (
    <KeyboardAvoidingView
      style={styles.flex}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView
        contentContainerStyle={styles.content}
        keyboardShouldPersistTaps="handled"
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              void loadCalendar(true);
              void loadOutbox();
            }}
            tintColor={Colors.accent}
          />
        }>
        <View style={styles.container}>
          {actionNotice ? (
            <Banner variant={actionNotice.variant} message={actionNotice.message} />
          ) : null}
          {loadError ? <Banner variant="error" message={loadError} /> : null}

          {pendingOutbox.length > 0 ? (
            <View style={styles.outboxCard}>
              <Banner
                variant="warning"
                message={`Oznaczenia „Zrobione” czekają na wysłanie: ${pendingOutbox.length}`}
              />
              <SecondaryButton
                label="Wyślij teraz"
                loading={flushing}
                onPress={() => {
                  void handleManualFlush();
                }}
              />
            </View>
          ) : null}

          {rejectedOutbox.map((item) => (
            <View key={item.idempotencyKey} style={styles.outboxCard}>
              <Banner
                variant="error"
                message={`Wykonanie przypomnienia${
                  item.reminderTitle ? ` „${item.reminderTitle}”` : ''
                } z ${formatDateTimePl(item.occurredAt)} zostało odrzucone: ${
                  item.lastError ?? 'błąd zapisu.'
                }`}
              />
              <SecondaryButton
                label="Usuń z kolejki"
                onPress={() => {
                  void outbox.dismissItem(item.idempotencyKey);
                }}
              />
            </View>
          ))}

          <View style={styles.card}>
            <View style={styles.topActionRow}>
              <View style={styles.flex}>
                <PrimaryButton
                  label="Dodaj przypomnienie"
                  onPress={() => {
                    if (tanks.length === 0) {
                      router.push('/(tabs)/zbiorniki');
                      return;
                    }
                    openCreateForm();
                  }}
                />
              </View>
            </View>

            {meta && meta.reminder_limit !== null ? (
              <Text style={styles.limitText}>
                Aktywne przypomnienia: {meta.active_count} / {meta.reminder_limit}
              </Text>
            ) : null}

            {tanks.length > 1 ? (
              <View style={styles.filterBlock}>
                <Text style={styles.filterLabel}>Zbiornik</Text>
                <ChoiceChipGroup
                  options={tankFilterOptions}
                  selected={selectedTankFilter}
                  onSelect={(next) => {
                    setSelectedTankFilter(next);
                    setSelectedDateIso(null);
                  }}
                />
              </View>
            ) : null}

            <View style={styles.filterBlock}>
              <Text style={styles.filterLabel}>Widok</Text>
              <ChoiceChipGroup
                options={VIEW_MODE_OPTIONS}
                selected={viewMode}
                onSelect={(next) => {
                  setViewMode(next);
                  if (next === 'list') {
                    setSelectedDateIso(null);
                  }
                }}
              />
            </View>

            <CheckboxField
              checked={includeCompleted}
              onToggle={() => setIncludeCompleted((prev) => !prev)}
              label="Pokaż wykonane w tym miesiącu"
            />
          </View>

          {formOpen ? (
            <View style={styles.card}>
              <Text style={styles.sectionTitle}>
                {editingReminderId !== null ? 'Edytuj przypomnienie' : 'Nowe przypomnienie'}
              </Text>
              {formSubmitError ? <Banner variant="error" message={formSubmitError} /> : null}

              {editingReminderId === null && tanks.length > 1 ? (
                <View style={styles.filterBlock}>
                  <Text style={styles.filterLabel}>Zbiornik</Text>
                  <ChoiceChipGroup
                    options={formTankOptions}
                    selected={formTankId}
                    onSelect={(val) => {
                      setFormTankId(val);
                      setFormErrors((prev) => ({ ...prev, tank_id: undefined }));
                    }}
                  />
                  {formErrors.tank_id ? (
                    <Text style={styles.inlineError}>{formErrors.tank_id}</Text>
                  ) : null}
                </View>
              ) : null}

              <View style={styles.filterBlock}>
                <Text style={styles.filterLabel}>Rodzaj czynności</Text>
                <ChoiceChipGroup
                  options={REMINDER_TYPE_OPTIONS}
                  selected={formType}
                  onSelect={(val) => {
                    setFormType(val);
                    setFormErrors((prev) => ({ ...prev, type: undefined }));
                  }}
                />
                {formErrors.type ? <Text style={styles.inlineError}>{formErrors.type}</Text> : null}
              </View>

              <TextField
                label="Nazwa (opcjonalnie)"
                value={formLabel}
                onChangeText={(val) => {
                  setFormLabel(val);
                  if (formErrors.label) {
                    setFormErrors((prev) => ({ ...prev, label: undefined }));
                  }
                }}
                placeholder="np. Test NO3 i PO4"
                error={formErrors.label}
              />

              <TextField
                label="Termin (RRRR-MM-DD)"
                value={formDueOn}
                onChangeText={(val) => {
                  setFormDueOn(val);
                  if (formErrors.due_on) {
                    setFormErrors((prev) => ({ ...prev, due_on: undefined }));
                  }
                }}
                placeholder="np. 2026-12-20"
                autoCapitalize="none"
                error={formErrors.due_on}
              />

              <View style={styles.dateShortcutsRow}>
                {[
                  { label: 'Dzisiaj', days: 0 },
                  { label: 'Jutro', days: 1 },
                  { label: 'Za 7 dni', days: 7 },
                  { label: 'Za 14 dni', days: 14 },
                ].map((shortcut) => (
                  <Pressable
                    key={shortcut.label}
                    accessibilityRole="button"
                    onPress={() => {
                      setFormDueOn(addDaysDateIso(shortcut.days));
                      setFormErrors((prev) => ({ ...prev, due_on: undefined }));
                    }}
                    style={({ pressed }) => [styles.shortcutChip, pressed && styles.pressed]}>
                    <Text style={styles.shortcutChipText}>{shortcut.label}</Text>
                  </Pressable>
                ))}
              </View>

              <TextField
                label="Powtarzaj co (dni, opcjonalnie)"
                value={formIntervalDays}
                onChangeText={(val) => {
                  setFormIntervalDays(val);
                  if (formErrors.interval_days) {
                    setFormErrors((prev) => ({ ...prev, interval_days: undefined }));
                  }
                }}
                placeholder="Zostaw puste dla jednorazowego"
                keyboardType="number-pad"
                error={formErrors.interval_days}
              />

              <View style={styles.stackActions}>
                <PrimaryButton
                  label={
                    editingReminderId !== null ? 'Zapisz zmiany' : 'Zapisz przypomnienie'
                  }
                  loading={savingForm}
                  onPress={() => {
                    void handleSaveForm();
                  }}
                />
                <SecondaryButton label="Anuluj" onPress={closeForm} />
              </View>
            </View>
          ) : null}

          <View style={styles.card}>
            <View style={styles.monthHeader}>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Poprzedni miesiąc"
                onPress={() => {
                  setMonthKey((prev) => shiftMonth(prev, -1));
                  setSelectedDateIso(null);
                }}
                style={({ pressed }) => [styles.monthNavButton, pressed && styles.pressed]}>
                <Text style={styles.monthNavText}>Poprzedni</Text>
              </Pressable>

              <Text style={styles.monthTitle}>{formatMonthTitlePl(monthKey)}</Text>

              <Pressable
                accessibilityRole="button"
                accessibilityLabel="Następny miesiąc"
                onPress={() => {
                  setMonthKey((prev) => shiftMonth(prev, 1));
                  setSelectedDateIso(null);
                }}
                style={({ pressed }) => [styles.monthNavButton, pressed && styles.pressed]}>
                <Text style={styles.monthNavText}>Następny</Text>
              </Pressable>
            </View>

            {viewMode === 'month' ? (
              <View style={styles.calendarGrid}>
                <View style={styles.weekdayRow}>
                  {WEEKDAY_SHORT_PL.map((dayName) => (
                    <Text key={dayName} style={styles.weekdayLabel}>
                      {dayName}
                    </Text>
                  ))}
                </View>

                {calendarGrid.map((week, weekIdx) => (
                  <View key={`week-${weekIdx}`} style={styles.weekRow}>
                    {week.map((cell) => {
                      const isSelected = selectedDateIso === cell.dateIso;
                      return (
                        <Pressable
                          key={cell.dateIso}
                          accessibilityRole="button"
                          accessibilityState={{ selected: isSelected }}
                          accessibilityLabel={`${formatDateOnlyPl(cell.dateIso)}, przypomnień: ${cell.totalCount}`}
                          onPress={() => {
                            setSelectedDateIso((prev) =>
                              prev === cell.dateIso ? null : cell.dateIso
                            );
                          }}
                          style={({ pressed }) => [
                            styles.dayCell,
                            !cell.inCurrentMonth && styles.dayCellOutside,
                            cell.isToday && styles.dayCellToday,
                            isSelected && styles.dayCellSelected,
                            pressed && styles.pressed,
                          ]}>
                          <Text
                            style={[
                              styles.dayNumber,
                              !cell.inCurrentMonth && styles.dayNumberOutside,
                              isSelected && styles.dayNumberSelected,
                            ]}>
                            {cell.dayNumber}
                          </Text>
                          {cell.totalCount > 0 ? (
                            <View style={styles.dotsRow}>
                              {cell.overdueCount > 0 ? (
                                <View style={[styles.dot, styles.dotOverdue]} />
                              ) : null}
                              {cell.pendingCount - cell.overdueCount > 0 ? (
                                <View style={[styles.dot, styles.dotPending]} />
                              ) : null}
                              {cell.doneCount > 0 ? (
                                <View style={[styles.dot, styles.dotDone]} />
                              ) : null}
                            </View>
                          ) : null}
                        </Pressable>
                      );
                    })}
                  </View>
                ))}

                {selectedDateIso ? (
                  <View style={styles.selectedDateBar}>
                    <Text style={styles.selectedDateText}>
                      Wybrany dzień: {formatDateOnlyPl(selectedDateIso)}
                    </Text>
                    <Pressable
                      accessibilityRole="button"
                      onPress={() => setSelectedDateIso(null)}
                      style={({ pressed }) => [styles.clearDayBtn, pressed && styles.pressed]}>
                      <Text style={styles.clearDayText}>Cały miesiąc</Text>
                    </Pressable>
                  </View>
                ) : null}
              </View>
            ) : null}
          </View>

          {loading && occurrences.length === 0 ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wczytywanie przypomnień…</Text>
            </View>
          ) : null}

          {!loading && tanks.length === 0 ? (
            <EmptyTabState
              title="Brak zbiorników"
              description="Dodaj najpierw swoje akwarium, aby planować badania wody i przypomnienia.">
              <View style={styles.emptyAction}>
                <PrimaryButton
                  label="Przejdź do zbiorników"
                  onPress={() => router.push('/(tabs)/zbiorniki')}
                />
              </View>
            </EmptyTabState>
          ) : null}

          {!loading && tanks.length > 0 && displayedOccurrences.length === 0 ? (
            <EmptyTabState
              title="Brak zaplanowanych przypomnień"
              description={
                selectedDateIso
                  ? `Brak przypomnień w dniu ${formatDateOnlyPl(selectedDateIso)}.`
                  : `Brak przypomnień w miesiącu ${formatMonthTitlePl(monthKey)}.`
              }
            />
          ) : null}

          {displayedOccurrences.map((view) => {
            const rawOcc = occurrences.find((item) => item.id === view.id);
            const isQueued = pendingOccurrenceIds.has(view.id);
            const isBusy = busyOccurrenceId === view.id;

            return (
              <View key={view.id} style={styles.card}>
                <View style={styles.occurrenceHeader}>
                  <View style={styles.occurrenceMain}>
                    <Text style={styles.occurrenceTitle}>{view.title}</Text>
                    <Text style={styles.occurrenceMeta}>
                      {view.typeLabel} | Termin: {view.dueOnLabel} | {view.intervalLabel}
                    </Text>
                    {selectedTankFilter === ALL_TANKS_FILTER ? (
                      <Text style={styles.occurrenceMeta}>Zbiornik: {view.tankName}</Text>
                    ) : null}
                    {view.isDone ? (
                      <Text style={styles.occurrenceMeta}>
                        Wykonano: {view.completedAtLabel}
                      </Text>
                    ) : null}
                  </View>

                  <View
                    style={[
                      styles.statusBadge,
                      view.isOverdue && styles.statusBadgeOverdue,
                      view.isDone && styles.statusBadgeDone,
                    ]}>
                    <Text
                      style={[
                        styles.statusBadgeText,
                        view.isOverdue && styles.statusBadgeTextOverdue,
                        view.isDone && styles.statusBadgeTextDone,
                      ]}>
                      {view.statusLabel}
                    </Text>
                  </View>
                </View>

                {isQueued ? (
                  <View style={styles.pendingPill}>
                    <Text style={styles.pendingPillText}>Czeka na wysłanie</Text>
                  </View>
                ) : null}

                {view.readOnly ? (
                  <Banner
                    variant="info"
                    message={
                      view.readOnlyMessage ??
                      'To przypomnienie jest tylko do odczytu na koncie Free.'
                    }
                  />
                ) : null}

                <View style={styles.stackActions}>
                  {!view.isDone && rawOcc ? (
                    <>
                      {!isQueued ? (
                        <PrimaryButton
                          label="Zrobione"
                          loading={isBusy}
                          onPress={() => {
                            void handleCompleteOccurrence(rawOcc, view.title);
                          }}
                        />
                      ) : null}
                      <SecondaryButton
                        label="Edytuj"
                        onPress={() => openEditForm(rawOcc)}
                      />
                    </>
                  ) : null}

                  {confirmDeleteReminderId === view.reminderId ? (
                    <View style={styles.confirmBox}>
                      <Text style={styles.mutedText}>
                        Usunąć przypomnienie „{view.title}”?
                      </Text>
                      <View style={styles.confirmRow}>
                        <View style={styles.flex}>
                          <DestructiveButton
                            label="Potwierdź usunięcie"
                            loading={deletingReminderId === view.reminderId}
                            onPress={() => {
                              void handleDeleteReminder(view.reminderId);
                            }}
                          />
                        </View>
                        <View style={styles.flex}>
                          <SecondaryButton
                            label="Anuluj"
                            onPress={() => setConfirmDeleteReminderId(null)}
                          />
                        </View>
                      </View>
                    </View>
                  ) : (
                    <DestructiveButton
                      label="Usuń"
                      variant="outline"
                      onPress={() => setConfirmDeleteReminderId(view.reminderId)}
                    />
                  )}
                </View>
              </View>
            );
          })}

          {activeSuggestionTankId !== null ? (
            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Podpowiedzi przypomnień</Text>
              {selectedTankFilter === ALL_TANKS_FILTER && tanks.length > 1 ? (
                <Text style={styles.mutedText}>
                  Zbiornik: {tankNameById[activeSuggestionTankId] ?? 'brak danych'}
                </Text>
              ) : null}

              {suggestionsLoading ? (
                <View style={styles.loadingRow}>
                  <ActivityIndicator size="small" color={Colors.accent} />
                  <Text style={styles.mutedText}>Sprawdzanie podpowiedzi…</Text>
                </View>
              ) : suggestionsLockedMessage ? (
                <View style={styles.stackActions}>
                  <Text style={styles.mutedText}>{suggestionsLockedMessage}</Text>
                  <SecondaryButton
                    label="Zobacz plan Pro"
                    onPress={() =>
                      showLimitNotice({
                        code: 'fishroom_required',
                        message: suggestionsLockedMessage,
                        readOnly: false,
                      })
                    }
                  />
                </View>
              ) : suggestionsError ? (
                <Banner variant="error" message={suggestionsError} />
              ) : mappedSuggestions.length === 0 ? (
                <Text style={styles.mutedText}>
                  Brak automatycznych podpowiedzi dla obecnej obsady, sprzętu i pomiarów. Dodaj
                  własny termin.
                </Text>
              ) : (
                <View style={styles.suggestionsList}>
                  {mappedSuggestions.map((suggestion) => (
                    <View key={suggestion.type} style={styles.suggestionItem}>
                      <Text style={styles.suggestionTitle}>{suggestion.label}</Text>
                      <Text style={styles.mutedText}>
                        Źródła: {suggestion.sources.map((s) => s.name).join(', ')}
                      </Text>
                      <EvidenceDisclosure evidence={suggestion.allEvidence} label="Dlaczego?" />
                      <SecondaryButton
                        label="Ustaw przypomnienie"
                        onPress={() => {
                          const validType = REMINDER_TYPE_OPTIONS.some(
                            (opt) => opt.value === suggestion.type
                          )
                            ? (suggestion.type as ReminderTypeValue)
                            : 'other';
                          openCreateForm(validType, activeSuggestionTankId);
                        }}
                      />
                    </View>
                  ))}
                </View>
              )}
            </View>
          ) : null}

          <SecondaryButton
            label="Preferencje powiadomień"
            onPress={() => router.push('/notifications' as Href)}
          />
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
    gap: Spacing.md,
  },
  outboxCard: {
    gap: Spacing.sm,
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
  loadingRow: {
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
  topActionRow: {
    flexDirection: 'row',
    gap: Spacing.sm,
  },
  limitText: {
    color: Colors.textMuted,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  filterBlock: {
    gap: Spacing.xs,
  },
  filterLabel: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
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
  inlineError: {
    color: Colors.danger,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  dateShortcutsRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  shortcutChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.border,
    backgroundColor: Colors.surfaceSubtle,
  },
  shortcutChipText: {
    color: Colors.text,
    fontSize: 13,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  monthHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
  },
  monthNavButton: {
    minHeight: TouchTarget.min,
    minWidth: TouchTarget.min,
    justifyContent: 'center',
    alignItems: 'center',
    paddingHorizontal: Spacing.sm,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.border,
    backgroundColor: Colors.surfaceSubtle,
  },
  monthNavText: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  monthTitle: {
    flex: 1,
    textAlign: 'center',
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  calendarGrid: {
    gap: Spacing.xs,
  },
  weekdayRow: {
    flexDirection: 'row',
  },
  weekdayLabel: {
    flex: 1,
    textAlign: 'center',
    color: Colors.textMuted,
    fontSize: 12,
    fontWeight: '600',
    paddingVertical: Spacing.xs,
    fontFamily: FontFamily,
  },
  weekRow: {
    flexDirection: 'row',
    gap: 4,
  },
  dayCell: {
    flex: 1,
    minHeight: TouchTarget.min,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.border,
    backgroundColor: Colors.surface,
    alignItems: 'center',
    justifyContent: 'center',
    paddingVertical: 4,
    gap: 3,
  },
  dayCellOutside: {
    backgroundColor: Colors.surfaceSubtle,
    borderColor: Colors.surfaceSubtle,
  },
  dayCellToday: {
    borderColor: Colors.accent,
  },
  dayCellSelected: {
    backgroundColor: Colors.accent,
    borderColor: Colors.accent,
  },
  dayNumber: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  dayNumberOutside: {
    color: Colors.textMuted,
  },
  dayNumberSelected: {
    color: Colors.white,
    fontWeight: '600',
  },
  dotsRow: {
    flexDirection: 'row',
    gap: 3,
    alignItems: 'center',
  },
  dot: {
    width: 6,
    height: 6,
    borderRadius: 3,
  },
  dotOverdue: {
    backgroundColor: Colors.danger,
  },
  dotPending: {
    backgroundColor: Colors.accent,
  },
  dotDone: {
    backgroundColor: Colors.success,
  },
  selectedDateBar: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: Spacing.sm,
    marginTop: Spacing.xs,
    paddingTop: Spacing.xs,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  selectedDateText: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  clearDayBtn: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.sm,
  },
  clearDayText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  emptyAction: {
    marginTop: Spacing.sm,
  },
  occurrenceHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  occurrenceMain: {
    flex: 1,
    gap: 3,
  },
  occurrenceTitle: {
    color: Colors.text,
    fontSize: 17,
    lineHeight: 23,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  occurrenceMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  statusBadge: {
    backgroundColor: Colors.accentSoftBg,
    borderWidth: 1,
    borderColor: Colors.accentSoftBorder,
    borderRadius: Radius.control,
    paddingVertical: 3,
    paddingHorizontal: Spacing.sm,
  },
  statusBadgeOverdue: {
    backgroundColor: Colors.dangerBg,
    borderColor: Colors.dangerBorder,
  },
  statusBadgeDone: {
    backgroundColor: Colors.successBg,
    borderColor: Colors.successBorder,
  },
  statusBadgeText: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  statusBadgeTextOverdue: {
    color: Colors.danger,
  },
  statusBadgeTextDone: {
    color: Colors.success,
  },
  pendingPill: {
    alignSelf: 'flex-start',
    backgroundColor: Colors.warningBg,
    borderWidth: 1,
    borderColor: Colors.warningBorder,
    borderRadius: Radius.control,
    paddingVertical: Spacing.xs,
    paddingHorizontal: Spacing.sm,
  },
  pendingPillText: {
    color: Colors.warning,
    fontSize: 13,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  stackActions: {
    gap: Spacing.sm,
  },
  confirmBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  confirmRow: {
    flexDirection: 'row',
    gap: Spacing.sm,
  },
  suggestionsList: {
    gap: Spacing.md,
  },
  suggestionItem: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
    backgroundColor: Colors.surface,
  },
  suggestionTitle: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.72,
  },
});
