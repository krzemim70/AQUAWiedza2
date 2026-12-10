import { CameraView, useCameraPermissions, type BarcodeScanningResult } from 'expo-camera';
import { useFocusEffect, useLocalSearchParams, useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  KeyboardAvoidingView,
  Linking,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';

import { ChoiceChipGroup, EvidenceDisclosure } from '@/components/aquarium';
import { DeliveryOffersList, ManualSupplyForm } from '@/components/supplies';
import {
  Banner,
  GuestAccountCard,
  LinkButton,
  PrimaryButton,
  SecondaryButton,
  TextField,
} from '@/components/ui';
import { Colors, FontFamily, Radius, Spacing, TouchTarget } from '@/constants/theme';
import {
  ApiRequestError,
  type BarcodeLookupData,
  type SupplyUnitValue,
  type TankSummary,
} from '@/lib/api';
import { parsePolishDecimal } from '@/lib/aquarium';
import { displayOrMissing } from '@/lib/plan';
import {
  addDaysDateIso,
  dateOnlyToOpenedAtIso,
  formatDateOnlyIso,
  formatDosageSummary,
  formatPackageVariantLabel,
  isValidDateOnlyIso,
  mapDeliveryOfferView,
  mapSupplyEvidenceToEvidenceItem,
  SUPPLY_UNITS,
  validateBarcode,
} from '@/lib/supplies';
import { useSession } from '@/state/session';

function normalizeUnitValue(raw?: string | null): SupplyUnitValue {
  if (raw === 'ml' || raw === 'g' || raw === 'szt' || raw === 'krople') {
    return raw;
  }
  return 'ml';
}

export default function ScannerScreen() {
  const router = useRouter();
  const routeParams = useLocalSearchParams<{ code?: string | string[] }>();
  const initialCode = Array.isArray(routeParams.code)
    ? (routeParams.code[0] ?? '')
    : (routeParams.code ?? '');
  const { api, isAuthenticated, isGuest } = useSession();
  const [permission, requestPermission] = useCameraPermissions();

  const [cameraActive, setCameraActive] = useState(true);
  // Kamera odpina się, gdy ekran traci fokus (np. przejście do innej karty lub ekranu).
  const [focused, setFocused] = useState(true);
  useFocusEffect(
    useCallback(() => {
      setFocused(true);
      return () => setFocused(false);
    }, [])
  );
  const [torchOn, setTorchOn] = useState(false);
  const [scanLocked, setScanLocked] = useState(false);

  const [manualCode, setManualCode] = useState(initialCode);
  const [codeError, setCodeError] = useState<string | null>(null);

  const [lookupLoading, setLookupLoading] = useState(false);
  const [lookupError, setLookupError] = useState<string | null>(null);
  const [lookupData, setLookupData] = useState<BarcodeLookupData | null>(null);
  const [notFoundInfo, setNotFoundInfo] = useState<{
    code: string;
    format: string;
    message: string;
  } | null>(null);
  const [manualAddOpen, setManualAddOpen] = useState(false);

  const [tanks, setTanks] = useState<TankSummary[]>([]);
  const [selectedTankId, setSelectedTankId] = useState<number | null>(null);

  const [packageAmountInput, setPackageAmountInput] = useState('');
  const [unitInput, setUnitInput] = useState<SupplyUnitValue>('ml');
  const [openedDateInput, setOpenedDateInput] = useState(() => formatDateOnlyIso());
  const [intervalDaysInput, setIntervalDaysInput] = useState('');
  const [manualReminderInput, setManualReminderInput] = useState('');
  const [saveErrors, setSaveErrors] = useState<Record<string, string>>({});
  const [saveFormError, setSaveFormError] = useState<string | null>(null);
  const [savingSupply, setSavingSupply] = useState(false);

  useEffect(() => {
    if (!isAuthenticated) {
      setTanks([]);
      setSelectedTankId(null);
      return;
    }
    let cancelled = false;
    void (async () => {
      try {
        const response = await api.getTanks();
        if (!cancelled) {
          setTanks(response.data);
          setSelectedTankId((prev) => prev ?? response.data[0]?.id ?? null);
        }
      } catch {
        // Lista zbiorników jest pomocnicza przy zapisie; błąd obsłużymy przy kolejnej akcji.
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [api, isAuthenticated]);

  const applyLookupPrefill = useCallback((data: BarcodeLookupData) => {
    if (data.package) {
      setPackageAmountInput(String(data.package.package_amount).replace('.', ','));
      setUnitInput(normalizeUnitValue(data.package.unit));
    } else {
      setPackageAmountInput('');
      setUnitInput(normalizeUnitValue(data.dosage?.unit));
    }
    setOpenedDateInput(formatDateOnlyIso());
    setIntervalDaysInput(
      data.dosage?.interval_days ? String(data.dosage.interval_days) : ''
    );
    setManualReminderInput('');
    setSaveErrors({});
    setSaveFormError(null);
  }, []);

  const performLookup = useCallback(
    async (rawCode: string, tankIdOverride?: number | null) => {
      const validation = validateBarcode(rawCode);
      if (!validation.ok) {
        setCodeError(validation.error);
        return;
      }

      setCodeError(null);
      setLookupError(null);
      setNotFoundInfo(null);
      setManualAddOpen(false);
      setScanLocked(true);
      setLookupLoading(true);

      const tankForCheck =
        isAuthenticated ? (tankIdOverride !== undefined ? tankIdOverride : selectedTankId) : null;

      try {
        const result = await api.lookupBarcode(validation.code, {
          tankId: tankForCheck,
        });
        setLookupData(result);
        applyLookupPrefill(result);
      } catch (error) {
        setLookupData(null);
        if (error instanceof ApiRequestError) {
          if (error.status === 404 && error.code === 'barcode_not_found') {
            setNotFoundInfo({
              code: validation.code,
              format: validation.format,
              message: error.message || 'Nie znamy tego kodu.',
            });
          } else if (error.status !== 401 && error.code !== 'consents_required') {
            setLookupError(error.message);
          }
        } else {
          setLookupError('Brak połączenia');
        }
      } finally {
        setLookupLoading(false);
      }
    },
    [api, applyLookupPrefill, isAuthenticated, selectedTankId]
  );

  function handleBarcodeScanned(result: BarcodeScanningResult) {
    if (scanLocked || lookupLoading) {
      return;
    }
    const raw = typeof result.data === 'string' ? result.data.trim() : '';
    if (raw === '') {
      return;
    }
    setScanLocked(true);
    setManualCode(raw);
    const validation = validateBarcode(raw);
    if (!validation.ok) {
      setCodeError(validation.error);
      setLookupData(null);
      setNotFoundInfo(null);
      return;
    }
    void performLookup(validation.code);
  }

  function handleResetScan() {
    setLookupData(null);
    setNotFoundInfo(null);
    setLookupError(null);
    setCodeError(null);
    setManualAddOpen(false);
    setSaveErrors({});
    setSaveFormError(null);
    setScanLocked(false);
    setCameraActive(true);
  }

  async function handleSelectTankForProduct(nextTankId: number) {
    setSelectedTankId(nextTankId);
    if (saveErrors.tank_id) {
      setSaveErrors((prev) => {
        const copy = { ...prev };
        delete copy.tank_id;
        return copy;
      });
    }
    if (lookupData) {
      try {
        const refreshed = await api.lookupBarcode(lookupData.code, { tankId: nextTankId });
        setLookupData(refreshed);
      } catch {
        // Zachowujemy poprzednie dane produktu, jeśli sprawdzenie przeciwwskazań się nie powiodło.
      }
    }
  }

  async function handleAddScannedSupply() {
    if (!lookupData) {
      return;
    }
    setSaveFormError(null);
    const errors: Record<string, string> = {};

    if (selectedTankId === null) {
      errors.tank_id = 'Wybierz zbiornik.';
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

    let intervalDays: number | null = null;
    if (lookupData.dosage?.verified && intervalDaysInput.trim() !== '') {
      const compactInterval = intervalDaysInput.trim();
      if (!/^\d+$/.test(compactInterval)) {
        errors.interval_days = 'Podaj liczbę całkowitą dni (od 1 do 3650).';
      } else {
        const parsed = Number.parseInt(compactInterval, 10);
        if (parsed < 1 || parsed > 3650) {
          errors.interval_days = 'Podaj liczbę całkowitą dni (od 1 do 3650).';
        } else {
          intervalDays = parsed;
        }
      }
    }

    const cleanReminder = manualReminderInput.trim();
    if (!lookupData.dosage?.verified && cleanReminder !== '' && !isValidDateOnlyIso(cleanReminder)) {
      errors.manual_reminder_on = 'Podaj termin przypomnienia w formacie RRRR-MM-DD.';
    }

    if (
      Object.keys(errors).length > 0 ||
      selectedTankId === null ||
      !amountParsed.ok ||
      amountParsed.value === null
    ) {
      setSaveErrors(errors);
      return;
    }

    setSaveErrors({});
    setSavingSupply(true);
    try {
      await api.createSupply({
        tank_id: selectedTankId,
        ean: lookupData.code,
        catalog_id: lookupData.record.catalog_id,
        unit: unitInput,
        package_amount: amountParsed.value,
        opened_at: openedAtIso,
        interval_days: lookupData.dosage?.verified ? intervalDays : null,
        manual_reminder_on: !lookupData.dosage?.verified && cleanReminder !== '' ? cleanReminder : null,
      });
      router.replace({
        pathname: '/(tabs)/zapasy',
        params: { notice: 'Dodano produkt do moich zapasów.' },
      });
    } catch (error) {
      if (error instanceof ApiRequestError) {
        if (error.status === 422) {
          const nextErrors: Record<string, string> = {};
          for (const [key, messages] of Object.entries(error.fieldErrors)) {
            if (messages[0]) {
              nextErrors[key] = messages[0];
            }
          }
          setSaveErrors(nextErrors);
          if (nextErrors.supply) {
            setSaveFormError(nextErrors.supply);
          } else if (Object.keys(nextErrors).length === 0) {
            setSaveFormError(error.message);
          }
        } else if (error.status !== 401 && error.code !== 'consents_required') {
          setSaveFormError(error.message);
        }
      } else {
        setSaveFormError('Brak połączenia');
      }
    } finally {
      setSavingSupply(false);
    }
  }

  const showCameraPreview =
    Platform.OS !== 'web' &&
    Boolean(permission?.granted) &&
    cameraActive &&
    focused &&
    !lookupData &&
    !notFoundInfo;

  const tankOptions = tanks.map((tank) => ({
    value: tank.id,
    label: tank.name,
  }));

  const hasResultCard = lookupData !== null || notFoundInfo !== null;

  return (
    <KeyboardAvoidingView
      style={styles.flex}
      behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        <View style={styles.container}>
          {!hasResultCard ? (
            <View style={styles.card}>
              <Text style={styles.sectionTitle}>Aparat i skanowanie kodu</Text>

              {Platform.OS === 'web' ? (
                <Text style={styles.mutedText}>
                  Skanowanie aparatem działa w aplikacji na telefonie. W przeglądarce wpisz kod
                  EAN-13 lub UPC-A ręcznie poniżej.
                </Text>
              ) : !permission ? (
                <View style={styles.loadingRow}>
                  <ActivityIndicator size="small" color={Colors.accent} />
                  <Text style={styles.mutedText}>Sprawdzanie uprawnień aparatu…</Text>
                </View>
              ) : !permission.granted ? (
                <View style={styles.permissionBox}>
                  <Text style={styles.permissionTitle}>Dostęp do aparatu</Text>
                  <Text style={styles.mutedText}>
                    Aplikacja potrzebuje dostępu do aparatu, aby odczytywać kody kreskowe EAN-13 i
                    UPC-A z opakowań pokarmów i preparatów. Obraz jest przetwarzany wyłącznie na
                    urządzeniu i nie jest zapisywany ani wysyłany.
                  </Text>
                  {permission.canAskAgain ? (
                    <PrimaryButton
                      label="Zezwól na dostęp do aparatu"
                      onPress={() => {
                        void requestPermission();
                      }}
                    />
                  ) : (
                    <View style={styles.stackActions}>
                      <Banner
                        variant="info"
                        message="Dostęp do aparatu został zablokowany w ustawieniach telefonu. Możesz włączyć go w ustawieniach albo wpisać kod ręcznie poniżej."
                      />
                      <SecondaryButton
                        label="Otwórz ustawienia aplikacji"
                        onPress={() => {
                          void Linking.openSettings();
                        }}
                      />
                    </View>
                  )}
                </View>
              ) : showCameraPreview ? (
                <View style={styles.cameraSection}>
                  <View style={styles.cameraFrame}>
                    <CameraView
                      style={styles.camera}
                      facing="back"
                      enableTorch={torchOn}
                      barcodeScannerSettings={{
                        barcodeTypes: ['ean13', 'upc_a'],
                      }}
                      onBarcodeScanned={scanLocked ? undefined : handleBarcodeScanned}
                    />
                    <View pointerEvents="none" style={styles.scanOverlay}>
                      <View style={styles.scanTargetBox} />
                    </View>
                  </View>

                  <Text style={styles.mutedText}>
                    Skieruj aparat na kod kreskowy EAN-13 lub UPC-A na opakowaniu.
                  </Text>

                  <View style={styles.cameraControlsRow}>
                    <SecondaryButton
                      label={torchOn ? 'Wyłącz latarkę' : 'Włącz latarkę'}
                      onPress={() => setTorchOn((prev) => !prev)}
                    />
                    {scanLocked ? (
                      <SecondaryButton
                        label="Skanuj ponownie"
                        onPress={() => {
                          setCodeError(null);
                          setLookupError(null);
                          setScanLocked(false);
                        }}
                      />
                    ) : (
                      <SecondaryButton
                        label="Wstrzymaj aparat"
                        onPress={() => setCameraActive(false)}
                      />
                    )}
                  </View>
                </View>
              ) : (
                <View style={styles.stackActions}>
                  <Text style={styles.mutedText}>Podgląd aparatu jest wstrzymany.</Text>
                  <SecondaryButton
                    label="Włącz podgląd aparatu"
                    onPress={() => {
                      setScanLocked(false);
                      setCameraActive(true);
                    }}
                  />
                </View>
              )}
            </View>
          ) : null}

          <View style={styles.card}>
            <Text style={styles.sectionTitle}>Wpis ręczny kodu</Text>
            <TextField
              label="Kod EAN-13 lub UPC-A"
              value={manualCode}
              onChangeText={(value) => {
                setManualCode(value);
                if (codeError) {
                  setCodeError(null);
                }
              }}
              placeholder="np. 4004218294561"
              hint="13 cyfr (EAN-13) lub 12 cyfr (UPC-A) z poprawną cyfrą kontrolną."
              keyboardType="number-pad"
              returnKeyType="search"
              onSubmitEditing={() => {
                void performLookup(manualCode);
              }}
              error={codeError}
            />

            {!hasResultCard && (Platform.OS === 'web' || Boolean(permission?.granted)) ? (
              <PrimaryButton
                label="Sprawdź kod"
                loading={lookupLoading}
                onPress={() => {
                  void performLookup(manualCode);
                }}
              />
            ) : (
              <SecondaryButton
                label="Sprawdź kod"
                loading={lookupLoading}
                onPress={() => {
                  void performLookup(manualCode);
                }}
              />
            )}
          </View>

          {lookupLoading ? (
            <View style={styles.loadingCard}>
              <ActivityIndicator size="small" color={Colors.accent} />
              <Text style={styles.mutedText}>Wyszukiwanie produktu po kodzie…</Text>
            </View>
          ) : null}

          {lookupError ? <Banner variant="error" message={lookupError} /> : null}

          {notFoundInfo ? (
            <View style={styles.card}>
              <Text style={styles.productTitle}>Nie znamy tego kodu</Text>
              <Banner variant="info" message={notFoundInfo.message} />
              <Text style={styles.codeMeta}>
                Kod: {notFoundInfo.code} ({notFoundInfo.format})
              </Text>

              {isGuest ? (
                <GuestAccountCard
                  onRegister={() => router.push('/(auth)/register')}
                  onLogin={() => router.push('/(auth)/login')}
                />
              ) : (
                <View style={styles.stackActions}>
                  {!manualAddOpen ? (
                    <PrimaryButton
                      label="Dodaj zapas ręcznie"
                      onPress={() => setManualAddOpen(true)}
                    />
                  ) : (
                    <ManualSupplyForm
                      tanks={tanks}
                      initialTankId={selectedTankId}
                      submitLabel="Dodaj do moich zapasów"
                      primarySubmit
                      onSaved={() => {
                        router.replace({
                          pathname: '/(tabs)/zapasy',
                          params: { notice: 'Dodano produkt do moich zapasów.' },
                        });
                      }}
                      onCancel={() => setManualAddOpen(false)}
                      onOpenTanks={() => router.push('/(tabs)/zbiorniki')}
                    />
                  )}
                </View>
              )}

              <SecondaryButton label="Skanuj inny kod" onPress={handleResetScan} />
            </View>
          ) : null}

          {lookupData ? (
            <>
              <View style={styles.card}>
                <Text style={styles.eyebrow}>Wynik skanowania</Text>
                <Text style={styles.productTitle}>{displayOrMissing(lookupData.record.name)}</Text>
                <Text style={styles.codeMeta}>
                  {[
                    lookupData.record.producer,
                    lookupData.record.category,
                    lookupData.record.catalog_id,
                  ]
                    .filter(Boolean)
                    .join(' | ')}
                </Text>
                <Text style={styles.codeMeta}>
                  Kod: {lookupData.code} ({lookupData.format})
                </Text>

                <View style={styles.detailRow}>
                  <Text style={styles.metaLabel}>Wariant opakowania</Text>
                  <Text style={styles.metaValueTabular}>
                    {formatPackageVariantLabel(lookupData.package)}
                  </Text>
                </View>

                <View style={styles.dosageBox}>
                  <Text style={styles.subSectionTitle}>Dawkowanie</Text>
                  {lookupData.dosage && lookupData.dosage.verified ? (
                    <>
                      <Text style={styles.dosageValue}>
                        {formatDosageSummary(lookupData.dosage)}
                      </Text>
                      <EvidenceDisclosure
                        evidence={[mapSupplyEvidenceToEvidenceItem(lookupData.dosage.evidence)]}
                        label="Dlaczego? (źródło dawkowania)"
                      />
                    </>
                  ) : (
                    <>
                      <Text style={styles.dosageValue}>brak danych</Text>
                      <Text style={styles.mutedText}>
                        {lookupData.dosage_missing_reason ??
                          'brak danych dawkowania producenta w bazie'}
                      </Text>
                    </>
                  )}
                </View>

                {lookupData.contraindication_warning ? (
                  <Banner variant="warning" message={lookupData.contraindication_warning} />
                ) : null}

                {lookupData.contraindications.length > 0 ? (
                  <View style={styles.contraindicationsBox}>
                    <Text style={styles.subSectionTitle}>Przeciwwskazania z etykiety</Text>
                    {lookupData.contraindications.map((item, idx) => (
                      <View key={`${item.target}-${idx}`} style={styles.contraItem}>
                        <Text style={styles.contraLabel}>{item.label}</Text>
                        <Text style={styles.mutedText}>{item.quote}</Text>
                      </View>
                    ))}
                  </View>
                ) : null}

                {lookupData.offers.length > 0 ? (
                  <View style={styles.offersSection}>
                    <Text style={styles.subSectionTitle}>Oferty z dostawą</Text>
                    <DeliveryOffersList
                      offers={lookupData.offers.map(mapDeliveryOfferView)}
                    />
                  </View>
                ) : null}
              </View>

              {isGuest ? (
                <GuestAccountCard
                  onRegister={() => router.push('/(auth)/register')}
                  onLogin={() => router.push('/(auth)/login')}
                />
              ) : lookupData.can_save_supply ? (
                <View style={styles.card}>
                  <Text style={styles.sectionTitle}>Dodaj do moich zapasów</Text>

                  {saveFormError ? <Banner variant="error" message={saveFormError} /> : null}

                  {tanks.length === 0 ? (
                    <View style={styles.stackActions}>
                      <Banner
                        variant="info"
                        message="Dodaj najpierw zbiornik, aby zapisać produkt w Moich zapasach."
                      />
                      <PrimaryButton
                        label="Przejdź do zbiorników"
                        onPress={() => router.push('/(tabs)/zbiorniki')}
                      />
                    </View>
                  ) : (
                    <View style={styles.formBlock}>
                      <View style={styles.fieldBlock}>
                        <Text style={styles.fieldLabel}>Zbiornik</Text>
                        <ChoiceChipGroup
                          options={tankOptions}
                          selected={selectedTankId}
                          onSelect={(id) => {
                            void handleSelectTankForProduct(id);
                          }}
                        />
                        {saveErrors.tank_id ? (
                          <Text style={styles.inlineError}>{saveErrors.tank_id}</Text>
                        ) : null}
                      </View>

                      <TextField
                        label="Wielkość opakowania"
                        value={packageAmountInput}
                        onChangeText={(value) => {
                          setPackageAmountInput(value);
                          if (saveErrors.package_amount) {
                            setSaveErrors((prev) => {
                              const next = { ...prev };
                              delete next.package_amount;
                              return next;
                            });
                          }
                        }}
                        placeholder="np. 250"
                        keyboardType="decimal-pad"
                        error={saveErrors.package_amount}
                      />

                      <View style={styles.fieldBlock}>
                        <Text style={styles.fieldLabel}>Jednostka</Text>
                        <ChoiceChipGroup
                          options={SUPPLY_UNITS}
                          selected={unitInput}
                          onSelect={setUnitInput}
                        />
                      </View>

                      <TextField
                        label="Data otwarcia (RRRR-MM-DD)"
                        value={openedDateInput}
                        onChangeText={(value) => {
                          setOpenedDateInput(value);
                          if (saveErrors.opened_at) {
                            setSaveErrors((prev) => {
                              const next = { ...prev };
                              delete next.opened_at;
                              return next;
                            });
                          }
                        }}
                        placeholder="RRRR-MM-DD"
                        autoCapitalize="none"
                        error={saveErrors.opened_at}
                      />

                      {lookupData.dosage?.verified ? (
                        <TextField
                          label="Co ile dni stosujesz (opcjonalnie)"
                          value={intervalDaysInput}
                          onChangeText={(value) => {
                            setIntervalDaysInput(value);
                            if (saveErrors.interval_days) {
                              setSaveErrors((prev) => {
                                const next = { ...prev };
                                delete next.interval_days;
                                return next;
                              });
                            }
                          }}
                          placeholder="np. 7"
                          hint="Domyślnie wartość z etykiety producenta, jeśli jest podana."
                          keyboardType="number-pad"
                          error={saveErrors.interval_days}
                        />
                      ) : (
                        <>
                          <TextField
                            label="Ręczny termin przypomnienia (opcjonalnie)"
                            value={manualReminderInput}
                            onChangeText={(value) => {
                              setManualReminderInput(value);
                              if (saveErrors.manual_reminder_on) {
                                setSaveErrors((prev) => {
                                  const next = { ...prev };
                                  delete next.manual_reminder_on;
                                  return next;
                                });
                              }
                            }}
                            placeholder="RRRR-MM-DD"
                            hint="Brak danych dawkowania producenta w bazie. Ustaw własne przypomnienie."
                            autoCapitalize="none"
                            error={saveErrors.manual_reminder_on}
                          />
                          <View style={styles.quickDatesRow}>
                            <Pressable
                              accessibilityRole="button"
                              onPress={() => setManualReminderInput(addDaysDateIso(30))}
                              style={({ pressed }) => [
                                styles.quickDateChip,
                                pressed && styles.pressed,
                              ]}>
                              <Text style={styles.quickDateText}>Za 30 dni</Text>
                            </Pressable>
                            <Pressable
                              accessibilityRole="button"
                              onPress={() => setManualReminderInput(addDaysDateIso(60))}
                              style={({ pressed }) => [
                                styles.quickDateChip,
                                pressed && styles.pressed,
                              ]}>
                              <Text style={styles.quickDateText}>Za 60 dni</Text>
                            </Pressable>
                          </View>
                        </>
                      )}

                      <PrimaryButton
                        label="Dodaj do moich zapasów"
                        loading={savingSupply}
                        onPress={() => {
                          void handleAddScannedSupply();
                        }}
                      />
                    </View>
                  )}
                </View>
              ) : (
                <Banner
                  variant="info"
                  message="Ten produkt nie należy do kategorii pielęgnacji lub nie można go zapisać w Moich zapasach."
                />
              )}

              <View style={styles.footerActions}>
                <SecondaryButton label="Skanuj inny kod" onPress={handleResetScan} />
                <LinkButton label="Wróć do zapasów" onPress={() => router.back()} />
              </View>
            </>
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
  sectionTitle: {
    color: Colors.text,
    fontSize: 18,
    lineHeight: 24,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  subSectionTitle: {
    color: Colors.text,
    fontSize: 15,
    lineHeight: 20,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  eyebrow: {
    color: Colors.accent,
    fontSize: 12,
    fontWeight: '600',
    textTransform: 'uppercase',
    fontFamily: FontFamily,
  },
  productTitle: {
    color: Colors.text,
    fontSize: 20,
    lineHeight: 26,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  codeMeta: {
    color: Colors.textMuted,
    fontSize: 13,
    lineHeight: 18,
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  mutedText: {
    color: Colors.textMuted,
    fontSize: 14,
    lineHeight: 20,
    fontFamily: FontFamily,
  },
  permissionBox: {
    gap: Spacing.md,
  },
  permissionTitle: {
    color: Colors.text,
    fontSize: 16,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  cameraSection: {
    gap: Spacing.md,
  },
  cameraFrame: {
    height: 240,
    borderRadius: Radius.card,
    overflow: 'hidden',
    backgroundColor: Colors.text,
    position: 'relative',
  },
  camera: {
    flex: 1,
  },
  scanOverlay: {
    ...StyleSheet.absoluteFill,
    alignItems: 'center',
    justifyContent: 'center',
    padding: Spacing.xl,
  },
  scanTargetBox: {
    width: '85%',
    height: 110,
    borderWidth: 2,
    borderColor: Colors.white,
    borderRadius: Radius.control,
  },
  cameraControlsRow: {
    gap: Spacing.sm,
  },
  stackActions: {
    gap: Spacing.sm,
  },
  detailRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: Spacing.md,
    paddingTop: Spacing.xs,
    borderTopWidth: 1,
    borderTopColor: Colors.border,
  },
  metaLabel: {
    color: Colors.textMuted,
    fontSize: 14,
    fontFamily: FontFamily,
  },
  metaValueTabular: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  dosageBox: {
    backgroundColor: Colors.surfaceSubtle,
    borderWidth: 1,
    borderColor: Colors.border,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.xs,
  },
  dosageValue: {
    color: Colors.text,
    fontSize: 15,
    fontWeight: '600',
    fontVariant: ['tabular-nums'],
    fontFamily: FontFamily,
  },
  contraindicationsBox: {
    backgroundColor: Colors.warningBg,
    borderWidth: 1,
    borderColor: Colors.warningBorder,
    borderRadius: Radius.control,
    padding: Spacing.md,
    gap: Spacing.sm,
  },
  contraItem: {
    gap: 2,
  },
  contraLabel: {
    color: Colors.warning,
    fontSize: 14,
    fontWeight: '600',
    fontFamily: FontFamily,
  },
  offersSection: {
    gap: Spacing.sm,
    paddingTop: Spacing.xs,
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
  footerActions: {
    gap: Spacing.sm,
  },
  pressed: {
    opacity: 0.75,
  },
});
