import { Stack, useFocusEffect, useLocalSearchParams } from 'expo-router';
import { useCallback, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Platform,
  RefreshControl,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import {
  Banner,
  DestructiveButton,
  EmptyTabState,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing } from '@/constants/theme';
import {
  ApiRequestError,
  type JournalEntryItem,
  type JournalListMeta,
} from '@/lib/api';
import {
  mapJournalEntryView,
  mapJournalPaginationView,
  validateJournalEntryInput,
} from '@/lib/calendar';
import { formatDateOnlyIso } from '@/lib/supplies';
import { useSession } from '@/state/session';

const PER_PAGE = 20;

export default function TankJournalScreen() {
  const params = useLocalSearchParams<{ id?: string | string[] }>();
  const rawId = Array.isArray(params.id) ? params.id[0] : params.id;
  const tankId = rawId ? Number.parseInt(rawId, 10) : Number.NaN;
  const isValidId = Number.isInteger(tankId) && tankId > 0;

  const { api, isAuthenticated, showLimitNotice } = useSession();

  const [entries, setEntries] = useState<JournalEntryItem[]>([]);
  const [meta, setMeta] = useState<JournalListMeta | null>(null);
  const [page, setPage] = useState(1);
  const pageRef = useRef(1);
  const [lockedMessage, setLockedMessage] = useState<string | null>(null);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [notice, setNotice] = useState<{
    variant: 'success' | 'error' | 'info';
    message: string;
  } | null>(null);

  const [formOpen, setFormOpen] = useState(false);
  const [entryDate, setEntryDate] = useState(() => formatDateOnlyIso(new Date()));
  const [content, setContent] = useState('');
  const [dateError, setDateError] = useState<string | null>(null);
  const [contentError, setContentError] = useState<string | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
  const [deletingId, setDeletingId] = useState<number | null>(null);

  const loadJournal = useCallback(
    async (targetPage: number, isRefresh = false) => {
      if (!isValidId || !isAuthenticated) {
        setLoading(false);
        return;
      }
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setLoadError(null);

      try {
        const res = await api.getTankJournal(
          tankId,
          { page: targetPage, perPage: PER_PAGE },
          { skipLimitHandler: true }
        );
        setEntries(res.data);
        setMeta(res.meta);
        pageRef.current = res.meta.current_page;
        setPage(res.meta.current_page);
        setLockedMessage(null);
      } catch (error) {
        if (error instanceof ApiRequestError) {
          if (error.status === 403) {
            setEntries([]);
            setMeta(null);
            setLockedMessage(error.message);
          } else if (error.status !== 401 && error.code !== 'consents_required') {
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
    [api, isAuthenticated, isValidId, tankId]
  );

  useFocusEffect(
    useCallback(() => {
      if (isAuthenticated && isValidId) {
        void loadJournal(pageRef.current, false);
      }
    }, [isAuthenticated, isValidId, loadJournal])
  );

  const pagination = useMemo(() => (meta ? mapJournalPaginationView(meta) : null), [meta]);
  const mappedEntries = useMemo(() => entries.map(mapJournalEntryView), [entries]);

  if (!isValidId) {
    return (
      <View style={styles.centered}>
        <Banner variant="error" message="Nieprawidłowy identyfikator zbiornika." />
      </View>
    );
  }

  async function handleSaveEntry() {
    setDateError(null);
    setContentError(null);
    setFormError(null);
    setNotice(null);

    const validation = validateJournalEntryInput({ entryDate, content });
    if (!validation.ok) {
      setDateError(validation.errors.entry_date ?? null);
      setContentError(validation.errors.content ?? null);
      return;
    }

    setSaving(true);
    try {
      await api.createJournalEntry(tankId, validation.value);
      setContent('');
      setEntryDate(formatDateOnlyIso(new Date()));
      setFormOpen(false);
      setNotice({ variant: 'success', message: 'Dodano wpis do dziennika.' });
      await loadJournal(1, true);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          setDateError(error.fieldErrors.entry_date?.[0] ?? null);
          setContentError(error.fieldErrors.content?.[0] ?? null);
          if (!error.fieldErrors.entry_date && !error.fieldErrors.content) {
            setFormError(error.message);
          }
        } else if (error.status === 403) {
          setFormError(error.message);
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setFormError(error.message);
        }
      } else {
        setFormError('Brak połączenia');
      }
    } finally {
      setSaving(false);
    }
  }

  async function handleDeleteEntry(entryId: number) {
    setNotice(null);
    setDeletingId(entryId);
    try {
      await api.deleteJournalEntry(tankId, entryId);
      setConfirmDeleteId(null);
      setNotice({ variant: 'success', message: 'Usunięto wpis z dziennika.' });
      const nextPage = entries.length === 1 && page > 1 ? page - 1 : page;
      await loadJournal(nextPage, true);
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status !== 401 && error.code !== 'consents_required') {
          setNotice({ variant: 'error', message: error.message });
        }
      } else {
        setNotice({ variant: 'error', message: 'Brak połączenia' });
      }
    } finally {
      setDeletingId(null);
    }
  }

  return (
    <>
      <Stack.Screen options={{ title: 'Dziennik zbiornika' }} />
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
                void loadJournal(page, true);
              }}
              tintColor={Colors.accent}
            />
          }>
          <View style={styles.container}>
            {loadError ? <Banner variant="error" message={loadError} /> : null}
            {notice ? <Banner variant={notice.variant} message={notice.message} /> : null}

            {loading && !meta && !lockedMessage ? (
              <View style={styles.loadingCard}>
                <ActivityIndicator size="small" color={Colors.accent} />
                <Text style={styles.mutedText}>Wczytywanie dziennika…</Text>
              </View>
            ) : null}

            {lockedMessage ? (
              <View style={styles.card}>
                <Text style={styles.sectionTitle}>Dziennik zbiornika</Text>
                <Text style={styles.mutedText}>{lockedMessage}</Text>
                <SecondaryButton
                  label="Zobacz plan Pro"
                  onPress={() =>
                    showLimitNotice({
                      code: 'fishroom_required',
                      message: lockedMessage,
                      readOnly: false,
                    })
                  }
                />
              </View>
            ) : null}

            {pagination ? (
              <>
                {pagination.readOnly ? (
                  <View style={styles.card}>
                    <Banner
                      variant="info"
                      message={
                        pagination.readOnlyMessage ??
                        'Dziennik jest w trybie tylko do odczytu. Możesz przeglądać i usuwać zapisane wpisy.'
                      }
                    />
                    <SecondaryButton
                      label="Zobacz plan Pro"
                      onPress={() =>
                        showLimitNotice({
                          code: 'fishroom_required',
                          message:
                            pagination.readOnlyMessage ??
                            'Dodawanie nowych wpisów do dziennika wymaga planu Pro.',
                          readOnly: true,
                        })
                      }
                    />
                  </View>
                ) : null}

                {pagination.canAdd ? (
                  formOpen ? (
                    <View style={styles.card}>
                      <Text style={styles.sectionTitle}>Nowy wpis w dzienniku</Text>
                      {formError ? <Banner variant="error" message={formError} /> : null}

                      <TextField
                        label="Data (RRRR-MM-DD)"
                        value={entryDate}
                        onChangeText={(val) => {
                          setEntryDate(val);
                          if (dateError) {
                            setDateError(null);
                          }
                        }}
                        placeholder="np. 2026-12-10"
                        autoCapitalize="none"
                        error={dateError}
                      />

                      <TextField
                        label="Treść wpisu"
                        value={content}
                        onChangeText={(val) => {
                          setContent(val);
                          if (contentError) {
                            setContentError(null);
                          }
                        }}
                        placeholder="Opisz prace, obserwacje lub zmiany w zbiorniku"
                        multiline
                        numberOfLines={4}
                        error={contentError}
                      />

                      <View style={styles.stackActions}>
                        <PrimaryButton
                          label="Zapisz wpis"
                          loading={saving}
                          onPress={() => {
                            void handleSaveEntry();
                          }}
                        />
                        <SecondaryButton
                          label="Anuluj"
                          onPress={() => {
                            setFormOpen(false);
                            setDateError(null);
                            setContentError(null);
                            setFormError(null);
                          }}
                        />
                      </View>
                    </View>
                  ) : (
                    <PrimaryButton
                      label="Dodaj wpis"
                      onPress={() => {
                        setNotice(null);
                        setFormOpen(true);
                      }}
                    />
                  )
                ) : null}

                {!loading && mappedEntries.length === 0 ? (
                  <EmptyTabState
                    title="Brak wpisów w dzienniku"
                    description="Zapisuj obserwacje, podmiany i zmiany wyposażenia, aby mieć pełną historię tego akwarium."
                  />
                ) : null}

                {mappedEntries.map((entry) => (
                  <View key={entry.id} style={styles.card}>
                    <View style={styles.entryHeader}>
                      <Text style={styles.entryDate}>{entry.entryDateLabel}</Text>
                      <Text style={styles.entryMeta}>Zapisano: {entry.createdAtLabel}</Text>
                    </View>

                    <Text style={styles.entryContent}>{entry.content}</Text>

                    {confirmDeleteId === entry.id ? (
                      <View style={styles.confirmBox}>
                        <Text style={styles.mutedText}>Usunąć ten wpis z dziennika?</Text>
                        <View style={styles.confirmRow}>
                          <View style={styles.flex}>
                            <DestructiveButton
                              label="Potwierdź usunięcie"
                              loading={deletingId === entry.id}
                              onPress={() => {
                                void handleDeleteEntry(entry.id);
                              }}
                            />
                          </View>
                          <View style={styles.flex}>
                            <SecondaryButton
                              label="Anuluj"
                              onPress={() => setConfirmDeleteId(null)}
                            />
                          </View>
                        </View>
                      </View>
                    ) : (
                      <DestructiveButton
                        label="Usuń wpis"
                        variant="outline"
                        onPress={() => setConfirmDeleteId(entry.id)}
                      />
                    )}
                  </View>
                ))}

                {pagination.lastPage > 1 ? (
                  <View style={styles.card}>
                    <Text style={styles.paginationText}>
                      Strona {pagination.currentPage} z {pagination.lastPage} (wpisów:{' '}
                      {pagination.total})
                    </Text>
                    <View style={styles.confirmRow}>
                      {pagination.hasPrevious ? (
                        <View style={styles.flex}>
                          <SecondaryButton
                            label="Poprzednia"
                            onPress={() => {
                              void loadJournal(pagination.currentPage - 1, false);
                            }}
                          />
                        </View>
                      ) : null}
                      {pagination.hasNext ? (
                        <View style={styles.flex}>
                          <SecondaryButton
                            label="Następna"
                            onPress={() => {
                              void loadJournal(pagination.currentPage + 1, false);
                            }}
                          />
                        </View>
                      ) : null}
                    </View>
                  </View>
                ) : null}
              </>
            ) : null}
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
    gap: Spacing.md,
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
  entryHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  entryDate: {
    color: Colors.accent,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  entryMeta: {
    color: Colors.textMuted,
    fontSize: 12,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  entryContent: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 22,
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
  paginationText: {
    color: Colors.textMuted,
    fontSize: 14,
    textAlign: 'center',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
});
