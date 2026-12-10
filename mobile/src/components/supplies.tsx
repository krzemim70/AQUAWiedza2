import * as WebBrowser from 'expo-web-browser';
import { useEffect, useState } from 'react';
import { Alert, Linking, Platform, Pressable, StyleSheet, Text, View } from 'react-native';

import { ChoiceChipGroup, EvidenceDisclosure } from '@/components/aquarium';
import {
  Banner,
  LinkButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type SupplyItem,
  type SupplyUnitValue,
  type TankSummary,
} from '@/lib/api';
import { parsePolishDecimal } from '@/lib/aquarium';
import {
  addDaysDateIso,
  dateOnlyToOpenedAtIso,
  formatDateOnlyIso,
  isValidDateOnlyIso,
  mapSupplyView,
  SUPPLY_UNITS,
  type DeliveryOfferView,
} from '@/lib/supplies';
import { useSession } from '@/state/session';

export async function openOfferUrl(url: string): Promise<void> {
  if (Platform.OS === 'web') {
    await Linking.openURL(url);
    return;
  }
  await WebBrowser.openBrowserAsync(url);
}

export function DeliveryOffersList({
  offers,
  emptyMessage = 'Brak dostępnych ofert z dostawą.',
}: {
  offers: DeliveryOfferView[];
  emptyMessage?: string;
}) {
  if (offers.length === 0) {
    return <Text style={styles.mutedText}>{emptyMessage}</Text>;
  }

  return (
    <View style={styles.offersList}>
      {offers.map((offer) => (
        <View key={offer.offerId} style={styles.offerRow}>
          <View style={styles.offerHeader}>
            <Text style={styles.offerShopName}>{offer.shopName}</Text>
            <Text style={styles.offerPrice}>{offer.priceLabel}</Text>
          </View>

          {offer.locationCity || offer.variant ? (
            <Text style={styles.offerMeta}>
              {[offer.locationCity, offer.variant].filter(Boolean).join(' | ')}
            </Text>
          ) : null}

          <View style={styles.offerDeliveryRow}>
            <Text style={styles.offerDelivery}>{offer.deliveryLabel}</Text>
            <Text style={styles.offerTotal}>Łącznie: {offer.totalLabel}</Text>
          </View>

          <SecondaryButton
            label="Przejdź do oferty"
            onPress={() => {
              void openOfferUrl(offer.offerUrl);
            }}
          />
        </View>
      ))}
    </View>
  );
}

export function ManualSupplyForm({
  tanks,
  initialTankId = null,
  initialCatalogId = '',
  submitLabel = 'Dodaj zapas',
  primarySubmit = false,
  onSaved,
  onCancel,
  onOpenTanks,
}: {
  tanks: TankSummary[];
  initialTankId?: number | null;
  initialCatalogId?: string;
  submitLabel?: string;
  primarySubmit?: boolean;
  onSaved: (supply: SupplyItem) => void;
  onCancel?: () => void;
  onOpenTanks?: () => void;
}) {
  const { api } = useSession();

  const [tankId, setTankId] = useState<number | null>(initialTankId ?? tanks[0]?.id ?? null);
  const [catalogId, setCatalogId] = useState(initialCatalogId);
  const [packageAmountInput, setPackageAmountInput] = useState('');
  const [unit, setUnit] = useState<SupplyUnitValue>('ml');
  const [openedDateInput, setOpenedDateInput] = useState(() => formatDateOnlyIso());
  const [manualReminderInput, setManualReminderInput] = useState('');

  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [formError, setFormError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (tankId === null && tanks.length > 0) {
      setTankId(initialTankId ?? tanks[0]?.id ?? null);
    }
  }, [initialTankId, tankId, tanks]);

  if (tanks.length === 0) {
    return (
      <View style={styles.manualEmpty}>
        <Banner
          variant="info"
          message="Najpierw dodaj zbiornik, aby móc zapisać zapas w Moich zapasach."
        />
        {onOpenTanks ? (
          <SecondaryButton label="Przejdź do zbiorników" onPress={onOpenTanks} />
        ) : null}
      </View>
    );
  }

  const tankOptions = tanks.map((tank) => ({
    value: tank.id,
    label: tank.name,
  }));

  function clearFieldError(field: string) {
    if (fieldErrors[field]) {
      setFieldErrors((prev) => {
        const next = { ...prev };
        delete next[field];
        return next;
      });
    }
  }

  async function handleSubmit() {
    setFormError(null);
    const errors: Record<string, string> = {};

    if (tankId === null) {
      errors.tank_id = 'Wybierz zbiornik.';
    }
    const cleanCatalogId = catalogId.trim().toUpperCase();
    if (cleanCatalogId === '') {
      errors.catalog_id = 'Podaj identyfikator produktu z katalogu pielęgnacji (np. CH0048).';
    }
    const amountParsed = parsePolishDecimal(packageAmountInput, {
      decimals: 2,
      min: 0.01,
      max: 999999,
    });
    if (!amountParsed.ok || amountParsed.value === null) {
      errors.package_amount = amountParsed.ok
        ? 'Podaj wielkość opakowania.'
        : amountParsed.error;
    }

    const openedAtIso = dateOnlyToOpenedAtIso(openedDateInput);
    if (!openedAtIso) {
      errors.opened_at = 'Podaj datę otwarcia w formacie RRRR-MM-DD.';
    }

    const cleanReminder = manualReminderInput.trim();
    if (cleanReminder !== '' && !isValidDateOnlyIso(cleanReminder)) {
      errors.manual_reminder_on = 'Podaj termin przypomnienia w formacie RRRR-MM-DD.';
    }

    if (Object.keys(errors).length > 0 || tankId === null || !amountParsed.ok || amountParsed.value === null) {
      setFieldErrors(errors);
      return;
    }

    setFieldErrors({});
    setSaving(true);
    try {
      const created = await api.createSupply({
        tank_id: tankId,
        catalog_id: cleanCatalogId,
        unit,
        package_amount: amountParsed.value,
        opened_at: openedAtIso,
        manual_reminder_on: cleanReminder !== '' ? cleanReminder : null,
      });
      onSaved(created);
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
          const supplyLimitMessage = nextErrors.supply;
          if (supplyLimitMessage) {
            setFormError(supplyLimitMessage);
          } else if (Object.keys(nextErrors).length === 0) {
            setFormError(error.message);
          }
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

  return (
    <View style={styles.formBlock}>
      {formError ? <Banner variant="error" message={formError} /> : null}

      <View style={styles.fieldBlock}>
        <Text style={styles.fieldLabel}>Zbiornik</Text>
        <ChoiceChipGroup
          options={tankOptions}
          selected={tankId}
          onSelect={(value) => {
            setTankId(value);
            clearFieldError('tank_id');
          }}
        />
        {fieldErrors.tank_id ? <Text style={styles.inlineError}>{fieldErrors.tank_id}</Text> : null}
      </View>

      <TextField
        label="Identyfikator produktu z katalogu"
        value={catalogId}
        onChangeText={(value) => {
          setCatalogId(value);
          clearFieldError('catalog_id');
        }}
        placeholder="np. CH0048 lub CH0021"
        hint="Kod preparatu lub karmy z katalogu pielęgnacji Aikwarium."
        autoCapitalize="characters"
        error={fieldErrors.catalog_id}
      />

      <TextField
        label="Wielkość opakowania"
        value={packageAmountInput}
        onChangeText={(value) => {
          setPackageAmountInput(value);
          clearFieldError('package_amount');
        }}
        placeholder="np. 250"
        keyboardType="decimal-pad"
        error={fieldErrors.package_amount}
      />

      <View style={styles.fieldBlock}>
        <Text style={styles.fieldLabel}>Jednostka</Text>
        <ChoiceChipGroup
          options={SUPPLY_UNITS}
          selected={unit}
          onSelect={(value) => {
            setUnit(value);
            clearFieldError('unit');
          }}
        />
        {fieldErrors.unit ? <Text style={styles.inlineError}>{fieldErrors.unit}</Text> : null}
      </View>

      <TextField
        label="Data otwarcia (RRRR-MM-DD)"
        value={openedDateInput}
        onChangeText={(value) => {
          setOpenedDateInput(value);
          clearFieldError('opened_at');
        }}
        placeholder="RRRR-MM-DD"
        autoCapitalize="none"
        error={fieldErrors.opened_at}
      />

      <TextField
        label="Ręczny termin przypomnienia (opcjonalnie)"
        value={manualReminderInput}
        onChangeText={(value) => {
          setManualReminderInput(value);
          clearFieldError('manual_reminder_on');
        }}
        placeholder="RRRR-MM-DD"
        hint="Przydatne dla produktów bez zweryfikowanego dawkowania producenta."
        autoCapitalize="none"
        error={fieldErrors.manual_reminder_on}
      />

      <View style={styles.quickDatesRow}>
        <Pressable
          accessibilityRole="button"
          onPress={() => {
            setManualReminderInput(addDaysDateIso(30));
            clearFieldError('manual_reminder_on');
          }}
          style={({ pressed }) => [styles.quickDateChip, pressed && styles.pressed]}>
          <Text style={styles.quickDateText}>Za 30 dni</Text>
        </Pressable>
        <Pressable
          accessibilityRole="button"
          onPress={() => {
            setManualReminderInput(addDaysDateIso(60));
            clearFieldError('manual_reminder_on');
          }}
          style={({ pressed }) => [styles.quickDateChip, pressed && styles.pressed]}>
          <Text style={styles.quickDateText}>Za 60 dni</Text>
        </Pressable>
        {manualReminderInput.trim() !== '' ? (
          <Pressable
            accessibilityRole="button"
            onPress={() => {
              setManualReminderInput('');
              clearFieldError('manual_reminder_on');
            }}
            style={({ pressed }) => [styles.quickDateChip, pressed && styles.pressed]}>
            <Text style={styles.quickDateText}>Wyczyść</Text>
          </Pressable>
        ) : null}
      </View>

      <View style={styles.formActions}>
        {primarySubmit ? (
          <PrimaryButton
            label={submitLabel}
            loading={saving}
            onPress={() => {
              void handleSubmit();
            }}
          />
        ) : (
          <SecondaryButton
            label={submitLabel}
            loading={saving}
            onPress={() => {
              void handleSubmit();
            }}
          />
        )}
        {onCancel ? <LinkButton label="Anuluj" onPress={onCancel} /> : null}
      </View>
    </View>
  );
}

export function SupplyCard({
  supply,
  pendingCount,
  busyAction,
  onRecordUse,
  onRecordRestock,
  onSaveManualReminder,
  onArchive,
  onOpenTank,
}: {
  supply: SupplyItem;
  pendingCount: number;
  busyAction: 'use' | 'restock' | 'reminder' | 'archive' | null;
  onRecordUse: (supply: SupplyItem) => void;
  onRecordRestock: (supply: SupplyItem) => void;
  onSaveManualReminder: (supply: SupplyItem, dateIso: string | null) => Promise<void>;
  onArchive: (supply: SupplyItem) => void;
  onOpenTank: (tankId: number) => void;
}) {
  const view = mapSupplyView(supply);
  const [reorderOpen, setReorderOpen] = useState(false);
  const [useBlockedMessage, setUseBlockedMessage] = useState<string | null>(null);
  const [reminderEditorOpen, setReminderEditorOpen] = useState(false);
  const [reminderInput, setReminderInput] = useState(view.manualReminderOn ?? '');
  const [reminderError, setReminderError] = useState<string | null>(null);

  useEffect(() => {
    setReminderInput(view.manualReminderOn ?? '');
  }, [view.manualReminderOn]);

  function handlePressUse() {
    if (!view.canRecordUse) {
      setUseBlockedMessage(
        view.missingDataReason ?? 'brak danych dawkowania producenta w bazie'
      );
      return;
    }
    setUseBlockedMessage(null);
    onRecordUse(supply);
  }

  async function handleSaveReminder() {
    const trimmed = reminderInput.trim();
    if (trimmed !== '' && !isValidDateOnlyIso(trimmed)) {
      setReminderError('Podaj datę w formacie RRRR-MM-DD.');
      return;
    }
    setReminderError(null);
    try {
      await onSaveManualReminder(supply, trimmed !== '' ? trimmed : null);
      setReminderEditorOpen(false);
    } catch (error) {
      setReminderError(
        error instanceof Error ? error.message : 'Nie udało się zapisać terminu przypomnienia.'
      );
    }
  }

  function handleConfirmArchive() {
    if (Platform.OS === 'web') {
      onArchive(supply);
      return;
    }
    Alert.alert(
      'Archiwizuj zapas',
      `Czy na pewno chcesz usunąć „${view.name}” z aktywnej listy zapasów?`,
      [
        { text: 'Anuluj', style: 'cancel' },
        {
          text: 'Archiwizuj',
          style: 'destructive',
          onPress: () => onArchive(supply),
        },
      ]
    );
  }

  return (
    <View style={styles.supplyCard}>
      <View style={styles.supplyHeader}>
        <View style={styles.supplyHeaderMain}>
          <Text style={styles.supplyTitle}>{view.name}</Text>
          <Text style={styles.supplySub}>
            {view.tankName} | {view.catalogId} | Otwarto: {view.openedAtLabel}
          </Text>
        </View>
        {view.lowStock ? (
          <View style={styles.lowStockBadge}>
            <Text style={styles.lowStockBadgeText}>Niski stan</Text>
          </View>
        ) : null}
      </View>

      {pendingCount > 0 ? (
        <View style={styles.pendingPill}>
          <Text style={styles.pendingPillText}>Czeka na wysłanie: {pendingCount}</Text>
        </View>
      ) : null}

      <View style={styles.progressBlock}>
        <View style={styles.progressHeaderRow}>
          <Text style={styles.progressLabel}>Pozostało</Text>
          <Text style={styles.progressNumbers}>
            {view.remainingLabel} ({view.progressPercent}%)
          </Text>
        </View>
        <View style={styles.progressTrack} accessibilityRole="progressbar">
          <View
            style={[
              styles.progressFill,
              view.lowStock && styles.progressFillWarning,
              { width: `${view.progressPercent}%` },
            ]}
          />
        </View>
      </View>

      {view.hasForecast ? (
        <View style={styles.forecastBox}>
          <View style={styles.forecastRow}>
            <Text style={styles.metaLabel}>Prognoza do końca</Text>
            <Text
              style={[
                styles.forecastDays,
                view.lowStock && styles.forecastDaysWarning,
              ]}>
              {view.daysRemainingLabel}
            </Text>
          </View>
          <View style={styles.forecastRow}>
            <Text style={styles.metaLabel}>Dawka dla zbiornika</Text>
            <Text style={styles.metaValueTabular}>
              {view.dosePerUseLabel} ({view.intervalLabel})
            </Text>
          </View>
          {view.dosageEvidence.length > 0 ? (
            <EvidenceDisclosure evidence={view.dosageEvidence} label="Dlaczego? (dawkowanie)" />
          ) : null}
        </View>
      ) : (
        <View style={styles.noForecastBox}>
          <Text style={styles.noForecastTitle}>
            Prognoza zużycia: {view.missingDataReason ?? 'brak danych'}
          </Text>

          {view.needsTankVolume ? (
            <LinkButton
              label="Uzupełnij litraż w zbiorniku"
              onPress={() => onOpenTank(view.tankId)}
            />
          ) : null}

          <View style={styles.forecastRow}>
            <Text style={styles.metaLabel}>Twoje przypomnienie</Text>
            <Text style={styles.metaValueTabular}>{view.manualReminderLabel}</Text>
          </View>

          {view.readOnly ? null : !reminderEditorOpen ? (
            <Pressable
              accessibilityRole="button"
              onPress={() => setReminderEditorOpen(true)}
              style={({ pressed }) => [styles.inlineActionTap, pressed && styles.pressed]}>
              <Text style={styles.inlineActionText}>
                {view.manualReminderOn ? 'Zmień termin przypomnienia' : 'Ustaw ręczne przypomnienie'}
              </Text>
            </Pressable>
          ) : (
            <View style={styles.reminderEditor}>
              <TextField
                label="Termin przypomnienia (RRRR-MM-DD)"
                value={reminderInput}
                onChangeText={(value) => {
                  setReminderInput(value);
                  if (reminderError) {
                    setReminderError(null);
                  }
                }}
                placeholder="RRRR-MM-DD"
                autoCapitalize="none"
                error={reminderError}
              />
              <View style={styles.quickDatesRow}>
                <Pressable
                  accessibilityRole="button"
                  onPress={() => {
                    setReminderInput(addDaysDateIso(30));
                    setReminderError(null);
                  }}
                  style={({ pressed }) => [styles.quickDateChip, pressed && styles.pressed]}>
                  <Text style={styles.quickDateText}>Za 30 dni</Text>
                </Pressable>
                <Pressable
                  accessibilityRole="button"
                  onPress={() => {
                    setReminderInput(addDaysDateIso(60));
                    setReminderError(null);
                  }}
                  style={({ pressed }) => [styles.quickDateChip, pressed && styles.pressed]}>
                  <Text style={styles.quickDateText}>Za 60 dni</Text>
                </Pressable>
              </View>
              <View style={styles.reminderActions}>
                <SecondaryButton
                  label="Zapisz termin"
                  loading={busyAction === 'reminder'}
                  onPress={() => {
                    void handleSaveReminder();
                  }}
                />
                <LinkButton
                  label="Anuluj"
                  onPress={() => {
                    setReminderEditorOpen(false);
                    setReminderInput(view.manualReminderOn ?? '');
                    setReminderError(null);
                  }}
                />
              </View>
            </View>
          )}
        </View>
      )}

      {view.readOnly ? (
        <Banner
          variant="info"
          message={view.readOnlyMessage ?? 'Ten zapas jest tylko do odczytu na koncie Free.'}
        />
      ) : null}

      {useBlockedMessage ? <Banner variant="info" message={useBlockedMessage} /> : null}

      <View style={styles.actionsColumn}>
        {view.readOnly ? null : (
          <>
        <SecondaryButton
          label="Zastosowałem"
          loading={busyAction === 'use'}
          onPress={handlePressUse}
        />
        <SecondaryButton
          label="Otwórz nowe opakowanie"
          loading={busyAction === 'restock'}
          onPress={() => {
            setUseBlockedMessage(null);
            onRecordRestock(supply);
          }}
        />
          </>
        )}
        <SecondaryButton
          label={reorderOpen ? 'Ukryj propozycję zamówienia' : 'Zamów ponownie'}
          onPress={() => setReorderOpen((prev) => !prev)}
        />
      </View>

      {reorderOpen ? (
        <View style={styles.reorderSection}>
          <Text style={styles.reorderTitle}>Propozycja zamówienia</Text>
          <DeliveryOffersList
            offers={view.reorderOffers}
            emptyMessage="Brak dostępnych ofert z dostawą dla tego produktu."
          />
        </View>
      ) : null}

      <View style={styles.cardFooter}>
        <Pressable
          accessibilityRole="button"
          onPress={handleConfirmArchive}
          disabled={busyAction === 'archive'}
          style={({ pressed }) => [styles.archiveTap, pressed && styles.pressed]}>
          <Text style={styles.archiveText}>
            {busyAction === 'archive' ? 'Archiwizowanie…' : 'Archiwizuj zapas'}
          </Text>
        </Pressable>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  offersList: {
    gap: Spacing.md,
  },
  offerRow: {
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    backgroundColor: Colors.surface,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  offerHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
  },
  offerShopName: {
    flex: 1,
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  offerPrice: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  offerMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontFamily: FontFamily,
  },
  offerDeliveryRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    flexWrap: 'wrap',
    gap: Spacing.xs,
  },
  offerDelivery: {
    color: Colors.accent,
    fontSize: 13,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  offerTotal: {
    color: Colors.textMuted,
    fontSize: 13,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  manualEmpty: {
    gap: Spacing.md,
  },
  formBlock: {
    gap: Spacing.md,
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
  quickDatesRow: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: Spacing.sm,
  },
  quickDateChip: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
    paddingVertical: Spacing.sm,
    borderRadius: Radius.control,
    borderWidth: 1,
    borderColor: Colors.inputBorder,
    backgroundColor: Colors.surface,
  },
  quickDateText: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  formActions: {
    gap: Spacing.sm,
    marginTop: Spacing.xs,
  },
  supplyCard: {
    backgroundColor: Colors.surface,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.card,
    padding: Spacing.lg,
    gap: Spacing.md,
  },
  supplyHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    gap: Spacing.sm,
  },
  supplyHeaderMain: {
    flex: 1,
    gap: 2,
  },
  supplyTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  supplySub: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  lowStockBadge: {
    backgroundColor: Colors.warningBg,
    borderWidth: 1,
    borderColor: Colors.warningBorder,
    borderRadius: Radius.control,
    paddingVertical: 4,
    paddingHorizontal: Spacing.sm,
  },
  lowStockBadgeText: {
    color: Colors.warning,
    fontSize: 12,
    fontWeight: '600',
    fontFamily: FontFamily,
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
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  progressBlock: {
    gap: Spacing.xs,
  },
  progressHeaderRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'baseline',
    gap: Spacing.sm,
  },
  progressLabel: {
    color: Colors.textMuted,
    fontSize: 13,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  progressNumbers: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  progressTrack: {
    height: 8,
    borderRadius: 4,
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    overflow: 'hidden',
  },
  progressFill: {
    height: '100%',
    backgroundColor: Colors.accent,
  },
  progressFillWarning: {
    backgroundColor: Colors.warning,
  },
  forecastBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  noForecastBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  noForecastTitle: {
    color: Colors.text,
    fontSize: 14,
    lineHeight: 20,
    fontWeight: '500',
    fontFamily: FontFamily,
  },
  forecastRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  metaLabel: {
    color: Colors.textMuted,
    fontSize: 13,
    fontFamily: FontFamily,
  },
  metaValueTabular: {
    color: Colors.text,
    fontSize: 14,
    fontWeight: '500',
    fontVariant: ['tabular-nums'],
    textAlign: 'right',
    flexShrink: 1,
    fontFamily: FontFamily,
  },
  forecastDays: {
    color: Colors.accent,
    fontSize: 16,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  forecastDaysWarning: {
    color: Colors.warning,
  },
  inlineActionTap: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    alignSelf: 'flex-start',
  },
  inlineActionText: {
    color: Colors.accent,
    fontSize: 14,
    fontWeight: '500',
    textDecorationLine: 'underline',
    fontFamily: FontFamily,
  },
  reminderEditor: {
    gap: Spacing.sm,
    paddingTop: Spacing.xs,
  },
  reminderActions: {
    gap: Spacing.xs,
  },
  actionsColumn: {
    gap: Spacing.sm,
  },
  reorderSection: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  reorderTitle: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  cardFooter: {
    alignItems: 'flex-end',
    marginTop: Spacing.xs,
  },
  archiveTap: {
    minHeight: TouchTarget.min,
    justifyContent: 'center',
    paddingHorizontal: Spacing.xs,
  },
  archiveText: {
    color: Colors.textMuted,
    fontSize: 13,
    fontWeight: '500',
    textDecorationLine: 'underline',
    fontFamily: FontFamily,
  },
  pressed: {
    opacity: 0.75,
  },
});
