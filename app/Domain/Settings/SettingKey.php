<?php

namespace App\Domain\Settings;

use Closure;

/**
 * Definicje ustawień w kodzie: wartość domyślna (PoC), reguły walidacji (klucz `value` + zagnieżdżone), etykieta i grupa.
 * Pominięte (brak zatwierdzonej wartości): notifications.retry_policy, advisor.ruleset,
 * advisor.session.ttl_seconds.
 */
enum SettingKey: string
{
    case FishroomPrice = 'fishroom.price_grosze';
    case HomeNearbyRadius = 'shops.home_nearby_radius_km';
    case HomeNearbyFallbackRadius = 'shops.home_nearby_fallback_radius_km';
    case LocationRadii = 'shops.location_radii';
    case CityShopAlertLimit = 'shops.city_alert_limit';
    case FishroomCurrency = 'fishroom.currency';
    case FishroomPeriod = 'fishroom.period';
    case ProTrialDays = 'fishroom.trial_days';
    case DropFreeSelections = 'drop.free_selections';
    case DropCookieDays = 'drop.cookie_days';
    case DropIpEnabled = 'drop.ip_enabled';
    case DropIpLimit = 'drop.ip_limit';
    case DropIpDays = 'drop.ip_days';
    case DropAttemptRate = 'drop.attempt_rate';
    case TankLimit = 'aquarium.tank_limit';
    case EmailVerificationRequired = 'accounts.email_verification_required';
    case AdminTwoFactorRequired = 'accounts.admin_two_factor_required';
    case RegistrationTimer = 'identity.registration.timer_seconds';
    case RegistrationRate = 'identity.registration.rate';
    case ActivationLifetime = 'identity.activation.lifetime_seconds';
    case PendingCleanupBatch = 'identity.pending.cleanup_batch';
    case PendingRetentionDays = 'identity.pending.retention_days';
    case ExportIntervalMinutes = 'identity.export.interval_minutes';
    case PasswordMinLength = 'identity.password.min_length';
    case SocialLoginGoogle = 'identity.social.google_enabled';
    case SocialLoginApple = 'identity.social.apple_enabled';
    case ConsentVersion = 'identity.consents.version';
    case TankVolume = 'aquarium.tanks.volume_l';
    case EquipmentLimit = 'aquarium.equipment.limit';
    case ReminderHorizon = 'aquarium.reminders.horizon_days';
    case ReminderInterval = 'aquarium.reminders.interval_days';
    case ReminderLimit = 'aquarium.reminders.limit';
    case MeasurementHistoryDays = 'aquarium.measurements.history_days';
    case WarningRanges = 'aquarium.measurements.warning_ranges';
    case RedfieldMaxInput = 'aquarium.redfield.max_input_mg_l';
    case RedfieldZoneEdges = 'aquarium.redfield.zone_edges';
    case SearchMinChars = 'advisor.search.min_chars';
    case SearchMaxHits = 'advisor.search.max_hits';
    case SearchDebounce = 'advisor.search.debounce_ms';
    case ListingConfig = 'advisor.search.listing';
    case FitThresholds = 'advisor.ranking.fit_thresholds';
    case OutputPolicy = 'advisor.ranking.output_policy';
    case VerificationThresholds = 'advisor.verification.thresholds';
    case VerificationCorrections = 'advisor.verification.correction_rules';
    case GuidedAdvisorForTank = 'advisor.guided.tank_access';
    case AssistantDailyLimit = 'advisor.assistant.daily_limit';
    case TrackingDedupWindow = 'tracking.dedup_window_seconds';
    case TrackingRate = 'tracking.rate';
    case MetricsSampleTime = 'metrics.sample_time';
    case MetricsRollupTime = 'metrics.rollup_time';
    case MetricsTimezone = 'metrics.business_timezone';
    case ShopPublication = 'shops.publication.thresholds';
    case ShopAverageRounding = 'shops.publication.average_rounding';
    case ShopTiers = 'shops.plan.tiers';
    case ShopCommission = 'shops.commission.rates';
    case ShopCommissionEnabled = 'shops.commission.enabled';
    case ShopMinPrice = 'shops.offer.min_price_grosze';
    case ShopFreshness = 'shops.offer.freshness';
    case ShopLinkCheck = 'shops.offer.link_check';
    case ShopLeads = 'shops.leads.guest';
    case ShopCsvImport = 'shops.import.csv';
    case ShopLogo = 'shops.profile.logo';
    case ShopViews = 'shops.views.retention';
    case ShopActivation = 'shops.activation';
    case ShopOfferBounds = 'shops.offer.bounds';
    case ShopOrders = 'shops.orders';
    case CompatSeverity = 'aquarium.compat.severity';
    case CompatTemperament = 'aquarium.compat.temperament';
    case StockingCmPerLiter = 'aquarium.stocking.cm_per_liter';
    case CalculatorLimits = 'aquarium.calculators.limits';
    case CalculatorCo2 = 'aquarium.calculators.co2';
    case PlanLimit = 'aquarium.plan.limit';
    case RemindersAuto = 'aquarium.reminders.auto';
    case WaterHintsMap = 'advisor.water_hints.map';
    case WaterHintProducts = 'advisor.water_hints.products';
    case WaterHintProductMaxAgeHours = 'advisor.water_hints.product_max_age_hours';
    case WaterHintsChecks = 'advisor.water_hints.checks';
    case WaterHintsTolerance = 'advisor.water_hints.tolerance';
    case WaterHintsStaleDays = 'advisor.water_hints.stale_days';
    case ShopWatch = 'shops.watch';
    case ShopReviews = 'shops.reviews';
    case ShopPromo = 'shops.promo';
    case CampaignMinDiscount = 'campaigns.default_min_discount';
    case DemandMetrics = 'metrics.demand';
    case Supplies = 'aquarium.supplies';
    case PushNotifications = 'notifications.push';
    case MobilePush = 'notifications.mobile_push';
    case NotificationPolicy = 'notifications.policy';
    case MeasurementTrends = 'aquarium.measurements.trends';
    case TogetherSpeciesLimits = 'advisor.together.species_limits';
    case CreatorEnabled = 'advisor.creator.enabled';
    case CreatorStage3d = 'advisor.creator.stage3d';
    case CreatorSimulation = 'advisor.creator.simulation';
    case CreatorShopping = 'advisor.creator.shopping';
    case CreatorExtended = 'advisor.creator.extended';
    case CreatorSceneAutoAnchors = 'advisor.creator.scene_auto_anchors';
    case CreatorFishTriangleLimit = 'advisor.creator.fish_triangle_limit';
    case CreatorGuestOffers = 'advisor.creator.guest_offers';
    case CreatorShareLength = 'advisor.creator.share_length';
    case CatalogSpecSources = 'knowledge_base.spec.source_kinds';
    case ShowTestPhotos = 'knowledge_base.photos.show_test';
    case SpeciesPhotoMaxMb = 'knowledge_base.photos.max_mb';
    case SpeciesPhotoAllowedMimes = 'knowledge_base.photos.allowed_mimes';
    case ShopPhotosRequireApproval = 'knowledge_base.photos.shop_requires_approval';
    case SeoSitemapSections = 'seo.sitemap.sections';
    case ShopOrderDeadlines = 'shops.orders.deadlines';
    case ShopPaymentModes = 'shops.payments.modes';
    case ShopBilling = 'shops.billing';
    case ShopWithdrawalNotice = 'shops.orders.withdrawal_notice';
    case ShopTermsNoticeDays = 'shops.terms.min_notice_days';
    case ShopInStockPolicy = 'shops.in_stock.policy';
    case ShopDpaTerms = 'shops.dpa.terms';
    case ShopLocalDelivery = 'shops.local_delivery';
    case ShopShipping = 'shops.shipping';
    case ShopIntegrationApi = 'shops.integration.api';
    case ShopOrderMessages = 'shops.orders.messages';
    case ShopArchiveExport = 'shops.archive.export';
    case ServiceOffers = 'shops.services.offers';
    case ServiceRequests = 'shops.services.requests';
    case CookieConsent = 'privacy.cookie_consent';
    case AdSlotsPolicy = 'campaigns.ads';
    case CartUpsell = 'shops.cart.upsell';
    case ShopFeatured = 'shops.featured';
    case MobileApi = 'mobile.api';
    case AnalyticsRetentionMonths = 'analytics.retention_months';

    public function default(): mixed
    {
        return $this->definition()[0];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->definition()[1];
    }

    public function label(): string
    {
        return $this->definition()[2];
    }

    public function group(): string
    {
        return $this->definition()[3];
    }

    public function description(): ?string
    {
        return match ($this) {
            self::AdminTwoFactorRequired => 'Domyślnie włączone na produkcji; wyłączaj wyłącznie lokalnie.',
            self::ProTrialDays => 'Liczba dni jednorazowego okresu próbnego planu Pro bez podawania karty płatniczej.',
            self::MeasurementHistoryDays => 'Liczba dni wstecz dostępnych w historii pomiarów (null oznacza pełną historię bez limitu).',
            self::ReminderLimit => 'Maksymalna liczba aktywnych przypomnień na koncie (null oznacza brak limitu).',
            self::AssistantDailyLimit => 'Dzienna liczba pytań w Asystencie liczona dla doby w strefie wyświetlania (null oznacza brak limitu).',
            self::Supplies => 'Limit aktywnych pozycji zapasów na zbiornik (null oznacza brak limitu) i liczba dni wyprzedzenia powiadomienia.',
            self::MobilePush => 'Domyślnie wyłączone. Wysyłka powiadomień push na urządzenia mobilne przez Expo Push API.',
            default => null,
        };
    }

    /** @return array{mixed, array<string, mixed>, string, string} */
    private function definition(): array
    {
        $access = 'Konta i dostęp';
        $aquarium = 'Akwarium';
        $advisor = 'Doradca';
        $shops = 'Sklepy';
        $tracking = 'Tracking i metryki';
        $notifications = 'Powiadomienia';
        $knowledgeBase = 'Baza wiedzy';
        $system = 'System';
        $bool = ['value' => ['present', 'boolean']];
        $rate = fn () => self::obj(['max' => self::int(), 'window_seconds' => self::int()]);
        $ranges = ['ph' => [0, 14], 'temp_c' => [10, 40], 'kh' => [0, 50], 'gh' => [0, 50], 'no3' => [0, 500], 'po4' => [0, 10]];

        $warning = ['value' => ['required', 'array']];
        foreach ($ranges as $name => $_) {
            $warning["value.$name.min"] = ['required', 'numeric', 'min:0', 'max:1000'];
            $warning["value.$name.max"] = ['required', 'numeric', 'min:0', 'max:1000', "gte:value.$name.min"];
        }

        return match ($this) {
            self::HomeNearbyRadius => [10, ['value' => self::int(1, 20000)], 'Strona główna: promień odbioru (km)', $shops],
            self::HomeNearbyFallbackRadius => [30, ['value' => self::int(1, 20000)], 'Strona główna: dalszy promień odbioru (km)', $shops],
            self::LocationRadii => [
                ['options' => [10, 25, 50], 'default' => 25],
                [
                    ...self::obj([
                        'options' => ['required', 'array', 'min:1'],
                        'default' => self::int(1, 500),
                    ]),
                    'value.options.*' => [...self::int(1, 500), 'distinct'],
                ],
                'Okolica: dostępne promienie (km) i domyślny promień',
                $shops,
            ],
            self::CityShopAlertLimit => [3, ['value' => self::int(1, 50)], 'Powiadomienia o nowym sklepie w mieście: limit aktywnych próśb na konto', $shops],
            self::FishroomPrice => [1900, ['value' => self::int()], 'Fishroom: cena (grosze)', $access],
            self::FishroomCurrency => ['PLN', ['value' => ['required', 'string', 'size:3']], 'Fishroom: waluta', $access],
            self::FishroomPeriod => [
                ['count' => 1, 'unit' => 'month'],
                self::obj(['count' => self::int(), 'unit' => ['required', 'in:day,month']]),
                'Fishroom: domyślny okres nadania (liczba, day/month)', $access,
            ],
            self::ProTrialDays => [
                14,
                ['value' => self::int(1, 365)],
                'Okres próbny Pro (Fishroom): długość bez karty (dni)', $access,
            ],
            self::DropFreeSelections => [1, ['value' => self::int(0, 1000)], 'Drop: liczba bezpłatnych doborów gościa', $access],
            self::DropCookieDays => [30, ['value' => self::int(1, 3650)], 'Drop: okno bezpłatnych doborów w cookie (dni)', $access],
            self::DropIpLimit => [3, ['value' => self::int(1, 1000)], 'Drop: limit doborów na IP w oknie (gdy licznik IP włączony)', $access],
            self::DropIpDays => [30, ['value' => self::int(1, 3650)], 'Drop: okno licznika IP (dni)', $access],
            self::DropAttemptRate => [['max' => 20, 'window_seconds' => 3600], $rate(), 'Drop: techniczny limit prób na IP', $access],
            self::DropIpEnabled => [false, $bool, 'Drop: długookresowy licznik IP włączony', $access],
            self::TankLimit => [
                ['drop' => 0, 'tank' => 1, 'fishroom' => null],
                self::obj(['drop' => self::int(0), 'tank' => self::int(0), 'fishroom' => ['present', 'nullable', 'integer', 'min:0']]),
                'Limit zbiorników: Drop, Tank, Fishroom (null = bez limitu)', $aquarium,
            ],
            self::EmailVerificationRequired => [true, $bool, 'Wymagaj potwierdzenia adresu e-mail', $access],
            self::AdminTwoFactorRequired => [true, $bool, 'Wymagaj uwierzytelniania dwuskładnikowego dla administratorów', $access],
            self::RegistrationTimer => [['min' => 3, 'max' => 3600], self::minMax(0, 86400), 'Rejestracja: dopuszczalny wiek formularza (s)', $access],
            self::RegistrationRate => [['max' => 5, 'window_seconds' => 900], $rate(), 'Rejestracja: limit prób na IP', $access],
            self::ActivationLifetime => [604800, ['value' => self::int()], 'Ważność tokenu aktywacji (s)', $access],
            self::PendingCleanupBatch => [100, ['value' => self::int()], 'Czyszczenie nieaktywowanych: rozmiar partii', $access],
            self::PendingRetentionDays => [30, ['value' => self::int(1, 3650)], 'Czyszczenie nieaktywowanych: wiek konta (dni)', $access],
            self::ExportIntervalMinutes => [60, ['value' => self::int(1, 1440)], 'Eksport danych konta: odstęp między pobraniami (minuty)', $access],
            self::ConsentVersion => ['1', ['value' => ['required', 'string', 'max:16']], 'Wersja regulaminu i polityki prywatności (zmiana wymusza ponowną akceptację)', $access],
            self::SocialLoginGoogle => [false, $bool, 'Logowanie przez Google (strona i aplikacja; wymaga kluczy w konfiguracji serwera)', $access],
            self::SocialLoginApple => [false, $bool, 'Logowanie przez Apple (strona i aplikacja; wymaga kluczy w konfiguracji serwera)', $access],
            self::PasswordMinLength => [8, ['value' => self::int(1, 128)], 'Minimalna długość hasła (bajty)', $access],
            self::TankVolume => [['min' => 1, 'max' => 5000], self::minMax(1, 65535), 'Pojemność zbiornika (l)', $aquarium],
            self::EquipmentLimit => [50, ['value' => self::int()], 'Limit pozycji wyposażenia na zbiornik', $aquarium],
            self::ReminderHorizon => [30, ['value' => self::int()], 'Horyzont przypomnień (dni)', $aquarium],
            self::ReminderInterval => [['min' => 1, 'max' => 365], self::minMax(1, 65535), 'Interwał przypomnienia (dni)', $aquarium],
            self::ReminderLimit => [
                ['tank' => 3, 'fishroom' => null],
                self::obj([
                    'tank' => ['present', 'nullable', 'integer', 'min:0', 'max:1000'],
                    'fishroom' => ['present', 'nullable', 'integer', 'min:0', 'max:1000'],
                ]),
                'Limit aktywnych przypomnień: Free (Tank), Pro (Fishroom) (null = bez limitu)', $aquarium,
            ],
            self::MeasurementHistoryDays => [
                ['tank' => 30, 'fishroom' => null],
                self::obj([
                    'tank' => ['present', 'nullable', 'integer', 'min:1', 'max:3650'],
                    'fishroom' => ['present', 'nullable', 'integer', 'min:1', 'max:3650'],
                ]),
                'Historia pomiarów (dni wstecz): Free (Tank), Pro (Fishroom) (null = bez limitu)', $aquarium,
            ],
            self::WarningRanges => [array_map(fn (array $r) => ['min' => $r[0], 'max' => $r[1]], $ranges), $warning, 'Zakresy ostrzeżeń pomiarów', $aquarium],
            self::RedfieldMaxInput => [100, ['value' => ['required', 'numeric', 'gt:0', 'max:100']], 'Redfield: maks. wartość wejściowa (mg/l)', $aquarium],
            self::RedfieldZoneEdges => [[5, 10, 20, 30], self::increasing(4), 'Redfield: granice stref (rosnąco)', $aquarium],
            self::SearchMinChars => [3, ['value' => self::int()], 'Wyszukiwarka: min. liczba znaków', $advisor],
            self::SearchMaxHits => [20, ['value' => self::int()], 'Wyszukiwarka: maks. liczba wyników', $advisor],
            self::SearchDebounce => [150, ['value' => self::int(0, 10000)], 'Wyszukiwarka: debounce (ms)', $advisor],
            self::ListingConfig => [
                ['per_page' => 24, 'shop_per_page' => 12, 'similar_limit' => 4, 'complementary_limit' => 4, 'recent_views_limit' => 10],
                self::obj([
                    'per_page' => self::int(1, 100),
                    'shop_per_page' => ['sometimes', ...self::int(1, 100)],
                    'similar_limit' => self::int(1, 20),
                    'complementary_limit' => ['sometimes', ...self::int(1, 20)],
                    'recent_views_limit' => self::int(1, 50),
                ]),
                'Listy ofert, sklep i wyszukiwarka: wyników na stronę, ofert na stronę w sklepie, limit podobnych, uzupełniających i ostatnio oglądanych', $advisor,
            ],
            self::FitThresholds => [[50, 70, 85], self::list(self::int(0, 100), 'size:3'), 'Progi dopasowania (rosnąco)', $advisor],
            self::OutputPolicy => [
                ['cards' => 3, 'shortlist' => 5, 'include_ties' => true],
                self::obj(['cards' => self::int(), 'shortlist' => [...self::int(), 'gte:value.cards'], 'include_ties' => ['present', 'boolean']]),
                'Polityka wyniku rankingu', $advisor,
            ],
            self::VerificationThresholds => [[70, 90], self::list(self::int(0, 100), 'size:2'), 'Progi weryfikacji (rosnąco)', $advisor],
            self::VerificationCorrections => [
                [
                    'ph_acid' => ['acid buffer'],
                    'ph_other' => [],
                    'co2' => ['co2 system', 'co2 plus'],
                    'heating_category' => 'Ogrzewanie',
                    'percent' => 90,
                ],
                [
                    ...self::obj([
                        'ph_acid' => ['present', 'array'], 'ph_other' => ['present', 'array'], 'co2' => ['required', 'array', 'min:1'],
                        'heating_category' => ['required', 'string'], 'percent' => self::int(0, 100),
                    ]),
                    'value.ph_acid.*' => ['required', 'string'], 'value.ph_other.*' => ['required', 'string'], 'value.co2.*' => ['required', 'string'],
                ],
                'Korekta weryfikacji: frazy szukane w pielęgnacji (pH kwaśne, pH inne, CO2), kategoria sprzętu na temperaturę i procent korekty', $advisor,
            ],
            self::GuidedAdvisorForTank => [true, $bool, 'Kreator doradcy dostępny dla planu Tank (nie tylko Fishroom)', $advisor],
            self::AssistantDailyLimit => [
                ['tank' => 3, 'fishroom' => null],
                self::obj([
                    'tank' => ['present', 'nullable', 'integer', 'min:0', 'max:10000'],
                    'fishroom' => ['present', 'nullable', 'integer', 'min:0', 'max:10000'],
                ]),
                'Asystent: dzienny limit pytań dla Free (Tank) i Pro (Fishroom) (null = bez limitu)', $advisor,
            ],
            self::TrackingDedupWindow => [30, ['value' => self::int()], 'Tracker: okno deduplikacji (s)', $tracking],
            self::TrackingRate => [['max' => 60, 'window_seconds' => 60], $rate(), 'Tracker: limit żądań na klienta', $tracking],
            self::MetricsSampleTime => ['03:00', ['value' => ['required', 'date_format:H:i']], 'Godzina próbkowania metryk', $tracking],
            self::MetricsRollupTime => ['04:00', ['value' => ['required', 'date_format:H:i']], 'Godzina zamknięcia okresu', $tracking],
            self::MetricsTimezone => ['Europe/Warsaw', ['value' => ['required', 'timezone:all']], 'Strefa biznesowa', $tracking],
            self::ShopPublication => [
                ['start' => 50, 'keep' => 40, 'weak_periods' => 3],
                self::obj(['start' => self::int(), 'keep' => [...self::int(), 'lte:value.start'], 'weak_periods' => self::int()]),
                'Publikacja: próg startu, próg utrzymania, liczba słabych okresów', $shops,
            ],
            self::ShopAverageRounding => ['ceil', ['value' => ['required', 'in:ceil,floor,round']], 'Zaokrąglenie średniej (ceil/floor/round)', $shops],
            self::ShopTiers => [
                [['code' => 'S', 'min' => 50, 'max' => 100], ['code' => 'M', 'min' => 101, 'max' => 200], ['code' => 'L', 'min' => 201, 'max' => 400], ['code' => 'XL', 'min' => 401, 'max' => null]],
                ['value' => ['required', 'array', 'min:1'], 'value.*.code' => ['required', 'string', 'max:8', 'distinct'], 'value.*.min' => ['required', 'integer', 'min:0'], 'value.*.max' => ['nullable', 'integer', 'min:0']],
                'Pasma planów S/M/L/XL (liczba ofert)', $shops,
            ],
            self::ShopCommission => [
                ['bound_grosze' => 10000, 'low_bps' => 500, 'high_bps' => 200],
                self::obj(['bound_grosze' => self::int(), 'low_bps' => self::int(0, 10000), 'high_bps' => self::int(0, 10000)]),
                'Stawki afiliacyjne: granica (grosze), do granicy włącznie (bps), powyżej (bps)', $shops,
            ],
            self::ShopCommissionEnabled => [false, $bool, 'Prowizje włączone', $shops],
            self::ShopMinPrice => [100, ['value' => self::int(0, 100000000)], 'Minimalna cena oferty (grosze)', $shops],
            self::ShopFreshness => [
                ['warn_days' => 60, 'stale_days' => 90, 'stale_action' => 'warn_only', 'batch' => 200],
                self::obj(['warn_days' => self::int(), 'stale_days' => [...self::int(), 'gt:value.warn_days'], 'stale_action' => ['required', 'in:warn_only,hide'], 'batch' => self::int()]),
                'Aktualność oferty (ostrzeżenie, przeterminowanie, akcja, partia)', $shops,
            ],
            self::ShopLinkCheck => [
                ['interval_days' => 30, 'batch' => 20, 'timeout_seconds' => 4, 'max_redirects' => 3],
                self::obj(['interval_days' => self::int(), 'batch' => self::int(), 'timeout_seconds' => self::int(), 'max_redirects' => self::int(0, 20)]),
                'Kontrola linków ofert', $shops,
            ],
            self::ShopLeads => [
                ['token_hours' => 48, 'max_per_hour' => 5],
                self::obj(['token_hours' => self::int(), 'max_per_hour' => self::int()]),
                'Leady gości: ważność tokenu (h) i limit zgłoszeń na godzinę', $shops,
            ],
            self::ShopCsvImport => [
                ['max_bytes' => 10485760, 'max_rows' => 10000, 'validity_days' => 30, 'retention_hours' => 24],
                self::obj([
                    'max_bytes' => self::int(), 'max_rows' => self::int(),
                    'validity_days' => ['sometimes', ...self::int(1, 3650)],
                    'retention_hours' => ['sometimes', ...self::int(1, 8760)],
                ]),
                'Import CSV: limit pliku (bajty) i wierszy, domyślna ważność (dni) i czas przechowywania (godziny)', $shops,
            ],
            self::ShopLogo => [
                ['max_bytes' => 2097152, 'mimes' => ['image/png', 'image/jpeg', 'image/webp']],
                [
                    ...self::obj(['max_bytes' => self::int(), 'mimes' => ['required', 'array', 'min:1']]),
                    'value.mimes.*' => ['string', 'in:image/png,image/jpeg,image/webp'],
                ],
                'Logo sklepu: limit (bajty) i typy MIME', $shops,
            ],
            self::ShopViews => [
                ['click_buffer_days' => 30, 'view_rows' => 200, 'report_months' => 12, 'dashboard_publications' => 5],
                self::obj(['click_buffer_days' => self::int(), 'view_rows' => self::int(), 'report_months' => self::int(), 'dashboard_publications' => self::int()]),
                'Retencja i widoki sklepu (dni bufora kliknięć, wiersze, miesiące raportu, publikacje na pulpicie)', $shops,
            ],
            self::ShopActivation => [
                ['threshold' => 50, 'offer_limit' => 150],
                self::obj(['threshold' => self::int(), 'offer_limit' => [...self::int(), 'gte:value.threshold']]),
                'Sklepy: próg aktywacji i limit ofert (opublikowane, niewygasłe)', $shops,
            ],
            self::ShopOfferBounds => [
                ['max_price_grosze' => 10000000, 'max_qty' => 1000],
                self::obj(['max_price_grosze' => self::int(1, 4294967295), 'max_qty' => self::int(1, 1000000)]),
                'Oferta: maksymalna cena (grosze) i dostępna ilość', $shops,
            ],
            self::ShopOrders => [
                ['daily_orders' => 5, 'qty_min' => 1, 'qty_max' => 50, 'pseudonymize_days' => 90, 'report_hour' => 10],
                self::obj([
                    'daily_orders' => self::int(), 'qty_min' => self::int(1, 1000), 'qty_max' => [...self::int(1, 1000), 'gte:value.qty_min'],
                    'pseudonymize_days' => self::int(), 'report_hour' => self::int(0, 23),
                ]),
                'Zamówienia: dzienny limit zamówień klienta, ilość w pozycji (min, maks.), dni do pseudonimizacji, godzina raportu dobowego', $shops,
            ],
            self::CompatSeverity => [
                [
                    'tank_too_small' => 'warning', 'fish_too_large' => 'off', 'tank_type' => 'warning',
                    'temperature_pair' => 'warning', 'temperature_tank' => 'warning', 'ph_pair' => 'warning', 'ph_tank' => 'warning',
                    'temperament' => 'info', 'co2_missing' => 'info', 'stocking_load' => 'info',
                ],
                self::obj(array_fill_keys(
                    ['tank_too_small', 'fish_too_large', 'tank_type', 'temperature_pair', 'temperature_tank', 'ph_pair', 'ph_tank', 'temperament', 'co2_missing', 'stocking_load'],
                    ['required', 'in:conflict,warning,info,off'],
                )),
                'Zgodność obsady: ważność każdej kontroli (conflict/warning/info/off)', $aquarium,
            ],
            self::CompatTemperament => [
                [],
                [
                    'value' => ['present', 'array'], 'value.*' => ['array'],
                    'value.*.aggressor' => ['required', 'in:calm,moderate,aggressive'], 'value.*.other' => ['required', 'in:calm,moderate,aggressive'],
                ],
                'Zgodność obsady: dawne ustawienie par temperamentów', $aquarium,
            ],
            self::StockingCmPerLiter => [null, ['value' => ['present', 'nullable', 'numeric', 'gt:0', 'max:100']], 'Obciążenie cm ryby na litr: próg oceny (null = bez oceny)', $aquarium],
            self::CalculatorLimits => [
                [
                    'dimension_cm' => ['min' => 1, 'max' => 1000], 'volume_l' => ['min' => 1, 'max' => 65535], 'kh' => ['min' => 0, 'max' => 50],
                    'ph' => ['min' => 0, 'max' => 14], 'dose' => ['min' => 0, 'max' => 100000], 'fish_length_cm' => ['min' => 1, 'max' => 200], 'quantity' => ['min' => 1, 'max' => 10000],
                ],
                self::ranges(['dimension_cm', 'volume_l', 'kh', 'ph', 'dose', 'fish_length_cm', 'quantity']),
                'Kalkulatory: dopuszczalne zakresy wejść (min, maks.)', $aquarium,
            ],
            self::CalculatorCo2 => [
                ['factor' => 3, 'low_mg_l' => null, 'high_mg_l' => null, 'source' => null],
                self::obj([
                    'factor' => ['required', 'numeric', 'gt:0', 'max:100'], 'low_mg_l' => ['present', 'nullable', 'numeric', 'gt:0'],
                    'high_mg_l' => ['present', 'nullable', 'numeric', 'gt:0'], 'source' => ['present', 'nullable', 'string', 'max:500'],
                ]),
                'Kalkulator CO2: współczynnik wzoru, progi oceny (null = bez oceny) i opis źródła progów', $aquarium,
            ],
            self::PlanLimit => [
                ['drop' => 0, 'tank' => 1, 'fishroom' => null],
                self::obj(['drop' => self::int(0), 'tank' => self::int(0), 'fishroom' => ['present', 'nullable', 'integer', 'min:0']]),
                'Limit aktywnych planów nowego akwarium: Drop, Tank, Fishroom (null = bez limitu)', $aquarium,
            ],
            self::RemindersAuto => [
                array_fill_keys(['water_change_days', 'filter_cleaning_days', 'fertilization_days', 'water_test_after_days', 'consumable_lead_days'], null),
                self::obj(array_fill_keys(
                    ['water_change_days', 'filter_cleaning_days', 'fertilization_days', 'water_test_after_days', 'consumable_lead_days'],
                    ['present', 'nullable', 'integer', 'min:1', 'max:3650'],
                )),
                'Przypomnienia podpowiadane: interwały w dniach i wyprzedzenie dla preparatu (null = użytkownik wpisuje własny)', $aquarium,
            ],
            self::WaterHintsMap => [
                [],
                [
                    'value' => ['present', 'array'], 'value.*.problem' => ['required', 'in:ph_high,ph_low,temperature_low,temperature_high'],
                    'value.*.area' => ['required', 'in:fauna,flora,equipment,care'], 'value.*.id' => ['present', 'nullable', 'string', 'max:64'],
                    'value.*.category' => ['present', 'nullable', 'string', 'max:100'], 'value.*.phrase' => ['present', 'nullable', 'string', 'max:500'],
                ],
                'Podpowiedź z pomiaru: nieaktywna mapa produktów (z cytatami do kontroli katalogu)', $advisor,
            ],
            self::WaterHintProducts => [
                [[
                    'id' => 'CH0089',
                    'direction' => 'ph_down',
                    'quote' => 'Acid Buffer pozwala bezpiecznie obniżać pH w połączeniu z Alkaline Buffer, przy regularnej kontroli testami.',
                ]],
                [
                    'value' => ['present', 'array'],
                    'value.*.id' => ['required', 'string', 'regex:/^CH[0-9]+$/D', 'max:64', 'distinct'],
                    'value.*.direction' => ['required', 'in:ph_down'],
                    'value.*.quote' => ['required', 'string', 'max:500'],
                ],
                'Podpowiedź z pomiaru: preparaty z pełnymi opisami i kierunkiem działania (pusta lista wyłącza podpowiedzi)', $advisor,
            ],
            self::WaterHintProductMaxAgeHours => [24, ['value' => self::int(1, 8760)], 'Podpowiedź preparatu: maksymalny wiek pomiaru w godzinach', $advisor],
            self::WaterHintsChecks => [
                ['ph', 'temp_c'],
                ['value' => ['present', 'array'], 'value.*' => ['in:ph,temp_c', 'distinct']],
                'Podpowiedź z pomiaru: włączone kontrole (ph, temp_c)', $advisor,
            ],
            self::WaterHintsTolerance => [
                ['ph' => 0, 'temp_c' => 0],
                self::obj(['ph' => ['required', 'numeric', 'min:0', 'max:2'], 'temp_c' => ['required', 'numeric', 'min:0', 'max:10']]),
                'Podpowiedź z pomiaru: dawne ustawienie tolerancji odczytu', $advisor,
            ],
            self::WaterHintsStaleDays => [30, ['value' => self::int(1, 3650)], 'Podpowiedź z pomiaru: wiek pomiaru podawany od tylu dni', $advisor],
            self::ShopWatch => [
                ['tank' => 10, 'fishroom' => 100, 'retention_days' => 14],
                self::obj(['tank' => self::int(0), 'fishroom' => self::int(0), 'retention_days' => self::int(0, 3650)]),
                'Obserwowanie rekordów: limit aktywnych obserwacji (Tank, Fishroom) i dni przechowania po powiadomieniu', $shops,
            ],
            self::ShopReviews => [
                ['window_days' => 30, 'min_to_show' => 3, 'max_length' => 500],
                self::obj(['window_days' => self::int(), 'min_to_show' => self::int(), 'max_length' => self::int(1, 5000)]),
                'Opinie o sklepie: okno po odbiorze (dni), próg widoczności średniej, maks. długość komentarza', $shops,
            ],
            self::ShopPromo => [
                ['max_days' => 30, 'lookback_days' => 30, 'show_reference_price' => false],
                self::obj(['max_days' => self::int(), 'lookback_days' => self::int(), 'show_reference_price' => ['present', 'boolean']]),
                'Promocje: maks. długość (dni), okres odniesienia ceny (dni), pokazywanie ceny sprzed obniżki', $shops,
            ],
            self::CampaignMinDiscount => [null, ['value' => ['present', 'nullable', 'integer', 'min:0', 'max:100']], 'Kampanie: domyślna minimalna obniżka w procentach (null = brak)', $shops],
            self::DemandMetrics => [
                ['k' => 5, 'retention_days' => 400, 'region' => 'city'],
                self::obj(['k' => self::int(), 'retention_days' => self::int(), 'region' => ['required', 'in:city']]),
                'Statystyki popytu: próg k, retencja liczników (dni), poziom regionu', $tracking,
            ],
            self::Supplies => [
                ['tank' => 5, 'fishroom' => null, 'low_stock_lead_days' => 7],
                self::obj([
                    'tank' => ['present', 'nullable', 'integer', 'min:0'],
                    'fishroom' => ['present', 'nullable', 'integer', 'min:0'],
                    'low_stock_lead_days' => self::int(0, 3650),
                ]),
                'Zapasy: limit pozycji na zbiornik (Tank, Fishroom; null = bez limitu) i wyprzedzenie powiadomienia o niskim stanie (dni)', $aquarium,
            ],
            self::PushNotifications => [
                ['enabled' => true, 'reminder_hour' => 8, 'low_stock_default' => false],
                self::obj(['enabled' => ['present', 'boolean'], 'reminder_hour' => self::int(0, 23), 'low_stock_default' => ['present', 'boolean']]),
                'Powiadomienia push: włączone globalnie, godzina dziennej wysyłki przypomnień (czas wyświetlania), domyślna zgoda na kończące się zapasy', $notifications,
            ],
            self::MobilePush => [
                [
                    'enabled' => false,
                    'expo_api_url' => 'https://exp.host/--/api/v2/push/send',
                    'timeout_seconds' => 5,
                ],
                self::obj([
                    'enabled' => ['present', 'boolean'],
                    'expo_api_url' => ['required', 'string', 'max:500', 'url:https'],
                    'timeout_seconds' => ['sometimes', ...self::int(1, 30)],
                ]),
                'Mobilne powiadomienia push (Expo): włączenie kanału, adres usługi i limit czasu (s)',
                $notifications,
            ],
            self::NotificationPolicy => [
                ['quiet_hours_start' => '22:00', 'quiet_hours_end' => '08:00', 'daily_limit' => 3, 'unsubscribe_link_days' => 60],
                self::obj([
                    'unsubscribe_link_days' => ['sometimes', ...self::int(1, 365)],
                    'quiet_hours_start' => ['required', 'date_format:H:i'],
                    'quiet_hours_end' => ['required', 'date_format:H:i'],
                    'daily_limit' => self::int(1, 50),
                ]),
                'Powiadomienia: domyślna cisza nocna (od, do w strefie wyświetlania), dzienny limit powiadomień nietransakcyjnych i ważność linku wypisania (dni)', $notifications,
            ],
            self::MeasurementTrends => [
                ['min_points' => 3, 'windows_days' => [7, 30, 90]],
                [
                    ...self::obj(['min_points' => self::int(2, 1000), 'windows_days' => ['required', 'array', 'min:1']]),
                    'value.windows_days.*' => [...self::int(1, 3650), 'distinct'],
                ],
                'Trendy pomiarów: minimalna liczba punktów i okna czasowe (dni)', $aquarium,
            ],
            self::TogetherSpeciesLimits => [
                ['min' => 2, 'max' => 8],
                self::minMax(2, 50),
                'Publiczne „Czy razem?”: minimalna i maksymalna liczba gatunków', $advisor,
            ],
            self::CreatorEnabled => [true, $bool, 'Kreator akwarium włączony (globalny wyłącznik funkcji)', $advisor],
            self::CreatorStage3d => [true, $bool, 'Kreator: scena 3D (podgląd)', $advisor],
            self::CreatorSimulation => [true, $bool, 'Kreator: fakty symulacji', $advisor],
            self::CreatorShopping => [true, $bool, 'Kreator: realizacja akwarium i porównanie dostępności ofert', $advisor],
            self::CreatorExtended => [true, $bool, 'Kreator: rozszerzona aranżacja', $advisor],
            self::CreatorSceneAutoAnchors => [100, ['value' => self::int(1, 500)], 'Kreator: limit automatycznie rozmieszczanych sztuk', $advisor],
            self::CreatorFishTriangleLimit => [60000, ['value' => self::int(0, 1000000)], 'Kreator: próg trójkątów modeli ryb w scenie 3D', $advisor],
            self::CreatorShareLength => [7000, ['value' => self::int(1024, 7500)], 'Kreator: maksymalna długość zestawu w linku', $advisor],
            self::CreatorGuestOffers => [true, $bool, 'Kreator nowego akwarium: oferty sklepów widoczne dla gościa po wyborze miasta', $advisor],
            self::CatalogSpecSources => [
                ['catalog_quote', 'manufacturer_label', 'literature'],
                ['value' => ['required', 'array', 'min:1'], 'value.*' => ['required', 'string', 'in:catalog_quote,manufacturer_label,literature', 'distinct']],
                'Redakcja specyfikacji bazy: dozwolone rodzaje źródeł', $knowledgeBase,
            ],
            self::ShowTestPhotos => [
                false,
                $bool,
                'Pokazuj zdjęcia testowe na stronach publicznych',
                $knowledgeBase,
            ],
            self::SpeciesPhotoMaxMb => [
                12,
                ['value' => self::int(1, 1024)],
                'Zdjęcia gatunków: maks. rozmiar (MB)',
                $knowledgeBase,
            ],
            self::SpeciesPhotoAllowedMimes => [
                ['image/jpeg', 'image/png', 'image/webp'],
                [
                    'value' => ['required', 'array', 'min:1'],
                    'value.*' => ['required', 'string', 'in:image/jpeg,image/png,image/webp,image/gif,image/avif', 'distinct'],
                ],
                'Zdjęcia katalogu: dozwolone typy MIME',
                $knowledgeBase,
            ],
            self::ShopPhotosRequireApproval => [
                true,
                $bool,
                'Zdjęcia od sklepów wymagają zatwierdzenia',
                $knowledgeBase,
            ],
            self::SeoSitemapSections => [
                ['static' => true, 'pages' => true, 'categories' => true, 'promotions' => true, 'shops' => true, 'offers' => true, 'fauna' => true, 'flora' => true, 'equipment' => true, 'care' => true, 'decorations' => true, 'services' => true],
                self::obj([
                    ...array_fill_keys(
                        ['static', 'pages', 'promotions', 'fauna', 'flora', 'equipment', 'care'],
                        ['present', 'boolean'],
                    ),
                    'categories' => ['sometimes', 'boolean'],
                    'shops' => ['sometimes', 'boolean'],
                    'offers' => ['sometimes', 'boolean'],
                    'decorations' => ['sometimes', 'boolean'],
                    'services' => ['sometimes', 'boolean'],
                ]),
                'Mapa strony (sitemap.xml): włączone sekcje', $system,
            ],
            self::ShopOrderDeadlines => [
                ['decision_hours' => 24, 'customer_adjustment_hours' => 12, 'pickup_hours' => 48, 'payment_hours' => 24],
                self::obj([
                    'decision_hours' => self::int(1, 720),
                    'customer_adjustment_hours' => self::int(1, 720),
                    'pickup_hours' => self::int(1, 720),
                    'payment_hours' => self::int(1, 720),
                ]),
                'Zamówienia: terminy decyzji, korekty, odbioru i płatności (h)', $shops,
            ],
            self::ShopPaymentModes => [
                ['allowed_modes' => ['at_pickup'], 'default_mode' => 'at_pickup', 'online_timing' => 'after_confirm'],
                [
                    ...self::obj([
                        'allowed_modes' => ['required', 'array', 'min:1'],
                        'default_mode' => ['required', 'string', 'in:at_pickup'],
                        'online_timing' => ['required', 'string', 'in:after_confirm,before_confirm'],
                    ]),
                    'value.allowed_modes.*' => ['required', 'string', 'in:at_pickup', 'distinct'],
                ],
                'Płatności sklepów: dozwolone tryby, domyślny tryb i moment płatności online', $shops,
            ],
            self::ShopBilling => [
                [
                    'pilot_free' => true,
                    'subscription_enabled' => false,
                    'subscription_monthly_grosze' => 0,
                    'subscription_period_days' => 30,
                    'online_commission_enabled' => false,
                    'online_commission_bps' => 0,
                    'trial_days' => 60,
                    'grace_days' => 14,
                    'export_only_days' => 90,
                    'plans' => [
                        [
                            'code' => 'showcase',
                            'name' => 'Wizytówka i Rezerwacje',
                            'monthly_grosze' => 2900,
                            'offer_limit' => 500,
                            'online_commission_bps' => 400,
                            'backoffice_enabled' => false,
                        ],
                        [
                            'code' => 'backoffice',
                            'name' => 'Sklep i Magazyn',
                            'monthly_grosze' => 5900,
                            'offer_limit' => 2000,
                            'online_commission_bps' => 250,
                            'backoffice_enabled' => true,
                        ],
                    ],
                ],
                [
                    ...self::obj([
                        'pilot_free' => ['present', 'boolean'],
                        'subscription_enabled' => ['present', 'boolean'],
                        'subscription_monthly_grosze' => self::int(0, 100000000),
                        'subscription_period_days' => self::int(1, 365),
                        'online_commission_enabled' => ['present', 'boolean'],
                        'online_commission_bps' => self::int(0, 5000),
                        'trial_days' => self::int(0, 365),
                        'grace_days' => self::int(0, 365),
                        'export_only_days' => self::int(0, 3650),
                        'plans' => ['required', 'array', 'min:1'],
                    ]),
                    'value.plans.*.code' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/', 'distinct'],
                    'value.plans.*.name' => ['required', 'string', 'max:100'],
                    'value.plans.*.monthly_grosze' => self::int(0, 100000000),
                    'value.plans.*.offer_limit' => self::int(1, 100000),
                    'value.plans.*.online_commission_bps' => self::int(0, 5000),
                    'value.plans.*.backoffice_enabled' => ['present', 'boolean'],
                ],
                'Rozliczenia sklepów: pilot bez opłat, plany, okres próbny, karencja i prowizja online', $shops,
            ],
            self::ShopWithdrawalNotice => [
                [
                    'areas' => ['fauna'],
                    'version' => '1',
                    'text' => 'Zamówienie obejmuje żywe zwierzęta akwariowe odbierane osobiście w sklepie. W przypadku zawarcia umowy na odległość konsumentowi nie przysługuje prawo odstąpienia od umowy na podstawie art. 38 pkt 4 ustawy o prawach konsumenta (towar ulegający szybkiemu zepsuciu lub mający krótki termin przydatności do użycia). Nie wyłącza to odpowiedzialności sklepu za niezgodność towaru z umową. [Treść robocza do zatwierdzenia przez prawnika]',
                ],
                [
                    ...self::obj([
                        'areas' => ['present', 'array'],
                        'version' => ['required', 'string', 'max:16'],
                        'text' => ['required', 'string', 'min:20', 'max:2000'],
                    ]),
                    'value.areas.*' => ['required', 'string', 'in:fauna,flora,equipment,care', 'distinct'],
                ],
                'Zamówienia: pouczenie o braku prawa odstąpienia (obszary, wersja, treść)', $shops,
            ],
            self::ShopTermsNoticeDays => [
                15,
                ['value' => self::int(15, 365)],
                'Regulamin dla sklepów: minimalne wyprzedzenie zmian P2B (dni)', $shops,
            ],
            self::ShopInStockPolicy => [
                [
                    'integration_freshness_minutes' => 15,
                    'checkout_payment_minutes' => 15,
                    'paid_pickup_hours' => 48,
                    'auto_expire_paid_ready' => false,
                    'payout_hold_until_pickup' => false,
                    'allow_shop_disable_at_pickup' => true,
                    'cancel_rate_window_days' => 30,
                    'cancel_rate_max_bps' => 500,
                    'cancel_rate_min_orders' => 10,
                ],
                self::obj([
                    'integration_freshness_minutes' => self::int(1, 1440),
                    'checkout_payment_minutes' => self::int(5, 120),
                    'paid_pickup_hours' => self::int(12, 720),
                    'auto_expire_paid_ready' => ['present', 'boolean'],
                    'payout_hold_until_pickup' => ['present', 'boolean'],
                    'allow_shop_disable_at_pickup' => ['present', 'boolean'],
                    'cancel_rate_window_days' => self::int(7, 365),
                    'cancel_rate_max_bps' => self::int(0, 10000),
                    'cancel_rate_min_orders' => self::int(1, 1000),
                ]),
                'Oferty „Na stanie”: próg świeżości, terminy płatności/odbioru i wskaźnik anulowań', $shops,
            ],
            self::ShopDpaTerms => [
                [
                    'version' => '1.0',
                    'title' => 'Umowa powierzenia przetwarzania danych osobowych (art. 28 RODO): projekt do weryfikacji prawnika',
                    'summary' => 'Pierwsza wersja umowy powierzenia przetwarzania danych w module Sklep i Magazyn (projekt do weryfikacji prawnika).',
                    'body' => <<<'TEXT'
PROJEKT DO WERYFIKACJI PRAWNIKA: Umowa powierzenia przetwarzania danych osobowych (art. 28 RODO)

1. Strony i zakres powierzenia
Sklep (Administrator danych) powierza operatorowi serwisu Aikwarium (Podmiot przetwarzający) przetwarzanie danych osobowych wprowadzanych przez Sklep do zaplecza operacyjnego modułu „Sklep i Magazyn” wyłącznie w celu świadczenia usługi prowadzenia kartoteki dostawców, ewidencji dostaw oraz protokołów strat. Powierzenie nie obejmuje danych kupujących w zamówieniach składanych w serwisie Aikwarium (gdzie Sklep i Aikwarium są odrębnymi administratorami) ani sprzedaży stacjonarnej z lady, która nie zbiera danych klientów.

2. Kategorie danych i osób
Dane identyfikacyjne i kontaktowe dostawców prowadzących jednoosobową działalność gospodarczą lub ich przedstawicieli (nazwa, NIP, e-mail, telefon) oraz dane pracowników Sklepu wykonujących operacje magazynowe i podpisujących protokoły strat.

3. Obowiązki Podmiotu przetwarzającego (art. 28 ust. 3 RODO)
Podmiot przetwarzający przetwarza dane wyłącznie na udokumentowane polecenie Sklepu (poprzez korzystanie z panelu sklepu), zapewnia poufność osób dopuszczonych do przetwarzania, stosuje odpowiednie środki techniczne i organizacyjne (art. 32 RODO), pomaga Sklepowi w realizacji praw osób i zgłaszaniu naruszeń oraz informuje o podpowierzeniu usług hostingowych i infrastrukturalnych.

4. Czas trwania, eksport i usunięcie danych
Umowa obowiązuje przez czas korzystania z modułu „Sklep i Magazyn” oraz przez okres udostępnienia danych do eksportu po zakończeniu subskrypcji. Po upływie tego okresu dane powierzone podlegają usunięciu lub zwrotowi w formacie CSV/PDF/XML, o ile przepisy prawa nie wymagają ich dalszego przechowywania.

[Projekt do weryfikacji prawnika przed uruchomieniem produkcyjnym. Ten dokument stanowi projekt do weryfikacji prawnika.]
TEXT,
                ],
                self::obj([
                    'version' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9._-]{1,16}$/'],
                    'title' => ['required', 'string', 'max:255'],
                    'summary' => ['required', 'string', 'min:5', 'max:2000'],
                    'body' => ['required', 'string', 'min:20'],
                ]),
                'Umowa powierzenia RODO (moduł Sklep i Magazyn): wersja, tytuł, podsumowanie i treść', $shops,
            ],
            self::ShopLocalDelivery => [
                [
                    'max_radius_km' => 100,
                    'max_fee_grosze' => 50000,
                    'max_free_from_grosze' => 1000000,
                ],
                self::obj([
                    'max_radius_km' => self::int(1, 500),
                    'max_fee_grosze' => self::int(0, 100000000),
                    'max_free_from_grosze' => self::int(1, 100000000),
                ]),
                'Dowóz lokalny placówek: maks. promień (km), maks. opłata i maks. próg darmowego dowozu (grosze)', $shops,
            ],
            self::ShopShipping => [
                [
                    'max_methods_per_location' => 10,
                    'max_fee_grosze' => 50000,
                    'max_free_from_grosze' => 1000000,
                ],
                self::obj([
                    'max_methods_per_location' => self::int(1, 50),
                    'max_fee_grosze' => self::int(0, 100000000),
                    'max_free_from_grosze' => self::int(1, 100000000),
                ]),
                'Wysyłka kurierska placówek: maks. metod na placówkę, maks. cena i maks. próg darmowej wysyłki (grosze)', $shops,
            ],
            self::ShopIntegrationApi => [
                [
                    'enabled' => true,
                    'max_tokens_per_shop' => 5,
                    'requests_per_minute' => 120,
                    'stock_batch_per_minute' => 30,
                    'stock_batch_max_items' => 500,
                    'max_payload_bytes' => 1048576,
                    'invalid_auth_per_minute' => 20,
                    'idempotency_ttl_hours' => 24,
                    'pickup_code_max_attempts' => 5,
                    'webhook_timeout_seconds' => 5,
                    'webhook_backoff_seconds' => [60, 300, 1800, 7200, 28800],
                    'webhook_circuit_breaker_failures' => 20,
                    'webhook_secret_grace_hours' => 24,
                    'webhook_log_retention_days' => 14,
                    'deprecation_days' => 90,
                ],
                [
                    ...self::obj([
                        'enabled' => ['present', 'boolean'],
                        'max_tokens_per_shop' => self::int(1, 50),
                        'requests_per_minute' => self::int(10, 6000),
                        'stock_batch_per_minute' => self::int(1, 600),
                        'stock_batch_max_items' => self::int(1, 2000),
                        'max_payload_bytes' => self::int(16384, 5242880),
                        'invalid_auth_per_minute' => self::int(5, 300),
                        'idempotency_ttl_hours' => self::int(1, 168),
                        'pickup_code_max_attempts' => self::int(3, 20),
                        'webhook_timeout_seconds' => self::int(2, 15),
                        'webhook_backoff_seconds' => ['required', 'array', 'min:1', 'max:10'],
                        'webhook_circuit_breaker_failures' => self::int(3, 200),
                        'webhook_secret_grace_hours' => self::int(1, 168),
                        'webhook_log_retention_days' => self::int(1, 90),
                        'deprecation_days' => self::int(15, 365),
                    ]),
                    'value.webhook_backoff_seconds.*' => self::int(1, 86400),
                ],
                'Integracja API sklepów: limity zapytań, idempotencja, próby kodu odbioru i webhooki', $shops,
            ],
            self::ShopOrderMessages => [
                [
                    'max_length' => 1000,
                    'after_finish_days' => 14,
                    'rate_limit_max' => 20,
                    'rate_limit_window_minutes' => 60,
                    'notify_throttle_minutes' => 15,
                ],
                self::obj([
                    'max_length' => self::int(50, 5000),
                    'after_finish_days' => self::int(0, 365),
                    'rate_limit_max' => self::int(1, 500),
                    'rate_limit_window_minutes' => self::int(1, 1440),
                    'notify_throttle_minutes' => self::int(1, 1440),
                ]),
                'Wiadomości w zamówieniu: maks. długość, dni po zakończeniu, limit wysyłki i odstęp powiadomień', $shops,
            ],
            self::ShopArchiveExport => [
                [
                    'retention_hours' => 24,
                    'cooldown_minutes' => 60,
                ],
                self::obj([
                    'retention_hours' => self::int(1, 168),
                    'cooldown_minutes' => self::int(1, 1440),
                ]),
                'Eksport archiwum danych sklepu (ZIP): czas przechowywania pliku (h) i odstęp między generowaniami (min)', $shops,
            ],
            self::ServiceOffers => [
                [
                    'moderation_enabled' => false,
                    'max_per_shop' => 50,
                    'max_radius_km' => 150,
                    'min_price_grosze' => 100,
                    'max_price_grosze' => 10000000,
                    'max_photos' => 6,
                    'photo_max_mb' => 5,
                ],
                self::obj([
                    'moderation_enabled' => ['present', 'boolean'],
                    'max_per_shop' => self::int(1, 500),
                    'max_radius_km' => self::int(1, 500),
                    'min_price_grosze' => self::int(1, 100000000),
                    'max_price_grosze' => [...self::int(1, 4294967295), 'gte:value.min_price_grosze'],
                    'max_photos' => self::int(1, 20),
                    'photo_max_mb' => self::int(1, 25),
                ]),
                'Oferty usług: moderacja, limit na firmę, maks. promień dojazdu, zakres cen i zdjęcia', $shops,
            ],
            self::ServiceRequests => [
                [
                    'guest_enabled' => true,
                    'rate_per_ip_max' => 5,
                    'rate_per_ip_window_seconds' => 3600,
                    'daily_per_user' => 10,
                    'daily_per_email' => 10,
                    'form_timer_min_seconds' => 3,
                    'form_timer_max_seconds' => 3600,
                    'pseudonymize_days' => 90,
                    'messages_after_finish_days' => 14,
                    'message_max_length' => 1000,
                    'message_rate_limit_max' => 20,
                    'message_rate_limit_window_minutes' => 60,
                    'message_notify_throttle_minutes' => 15,
                ],
                self::obj([
                    'guest_enabled' => ['present', 'boolean'],
                    'rate_per_ip_max' => self::int(1, 500),
                    'rate_per_ip_window_seconds' => self::int(60, 86400),
                    'daily_per_user' => self::int(1, 200),
                    'daily_per_email' => self::int(1, 200),
                    'form_timer_min_seconds' => self::int(0, 600),
                    'form_timer_max_seconds' => [...self::int(60, 86400), 'gte:value.form_timer_min_seconds'],
                    'pseudonymize_days' => self::int(1, 3650),
                    'messages_after_finish_days' => self::int(0, 365),
                    'message_max_length' => self::int(50, 5000),
                    'message_rate_limit_max' => self::int(1, 500),
                    'message_rate_limit_window_minutes' => self::int(1, 1440),
                    'message_notify_throttle_minutes' => self::int(1, 1440),
                ]),
                'Zgłoszenia usług: goście, limity anty-spam, pseudonimizacja i parametry wątku wiadomości', $shops,
            ],
            self::CookieConsent => [
                [
                    'version' => '1',
                    'ttl_days' => 180,
                ],
                self::obj([
                    'version' => ['required', 'string', 'max:16', 'regex:/^[A-Za-z0-9._-]{1,16}$/'],
                    'ttl_days' => self::int(1, 365),
                ]),
                'Zgoda na ciasteczka: wersja i czas przechowywania (dni)', $access,
            ],
            self::AdSlotsPolicy => [
                [
                    'enabled' => true,
                    'external_enabled' => false,
                    'csp_hosts' => [
                        'script' => [],
                        'frame' => [],
                        'img' => [],
                        'connect' => [],
                    ],
                ],
                [
                    ...self::obj([
                        'enabled' => ['present', 'boolean'],
                        'external_enabled' => ['present', 'boolean'],
                        'csp_hosts' => ['required', 'array'],
                    ]),
                    'value.csp_hosts.script' => ['present', 'array', 'max:30'],
                    'value.csp_hosts.frame' => ['present', 'array', 'max:30'],
                    'value.csp_hosts.img' => ['present', 'array', 'max:30'],
                    'value.csp_hosts.connect' => ['present', 'array', 'max:30'],
                    'value.csp_hosts.script.*' => self::cspHostRule(),
                    'value.csp_hosts.frame.*' => self::cspHostRule(),
                    'value.csp_hosts.img.*' => self::cspHostRule(),
                    'value.csp_hosts.connect.*' => self::cspHostRule(),
                ],
                'Sloty reklamowe: włączenie, sieci zewnętrzne i dozwolone hosty CSP (script, frame, img, connect)', $system,
            ],
            self::CartUpsell => [
                [
                    'enabled' => true,
                    'free_delivery_multiplier' => 1.2,
                    'modal_items' => 6,
                    'cart_items' => 4,
                ],
                self::obj([
                    'enabled' => ['present', 'boolean'],
                    'free_delivery_multiplier' => ['required', 'numeric', 'gt:0', 'max:10'],
                    'modal_items' => self::int(0, 20),
                    'cart_items' => self::int(0, 20),
                ]),
                'Propozycje do koszyka: włączenie, mnożnik progu darmowej dostawy, limity w oknie i koszyku', $shops,
            ],
            self::ShopFeatured => [
                [
                    'home_limit' => 8,
                    'category_limit' => 3,
                    'product_limit' => 4,
                    'nearby_radius_km' => 30,
                    'max_days' => 30,
                    'max_per_shop' => 5,
                    'paid_enabled' => false,
                    'daily_price_grosze' => 0,
                ],
                self::obj([
                    'home_limit' => self::int(1, 50),
                    'category_limit' => ['sometimes', ...self::int(1, 20)],
                    'product_limit' => self::int(1, 20),
                    'nearby_radius_km' => ['sometimes', ...self::int(1, 500)],
                    'max_days' => self::int(1, 365),
                    'max_per_shop' => self::int(1, 100),
                    'paid_enabled' => ['present', 'boolean'],
                    'daily_price_grosze' => self::int(0, 100000000),
                ]),
                'Oferty promowane: limity wyświetlania (strona główna, dział, produkt), promień okolicy (km), maks. czas i limit na sklep oraz tryb płatny', $shops,
            ],
            self::MobileApi => [
                [
                    'enabled' => true,
                    'min_app_version' => '1.0.0',
                    'max_devices_per_user' => 5,
                    'idle_days' => 60,
                    'max_age_days' => 365,
                    'login_per_ip_per_minute' => 20,
                    'login_per_email_per_minute' => 5,
                    'login_per_email_global_max' => 30,
                    'login_per_email_global_window_seconds' => 900,
                    'delete_account_max_attempts' => 5,
                    'delete_account_window_seconds' => 900,
                    'invalid_auth_per_minute' => 20,
                    'max_payload_bytes' => 65536,
                    'measurement_max_future_days' => 1,
                    'measurement_max_past_days' => 365,
                    'requests_per_minute' => 120,
                    'guest_expensive_per_minute' => 30,
                ],
                self::obj([
                    'enabled' => ['present', 'boolean'],
                    'min_app_version' => ['required', 'string', 'max:32', 'regex:/^[0-9]+\.[0-9]+\.[0-9]+$/'],
                    'max_devices_per_user' => self::int(1, 50),
                    'idle_days' => self::int(1, 365),
                    'max_age_days' => [...self::int(1, 3650), 'gte:value.idle_days'],
                    'login_per_ip_per_minute' => self::int(1, 600),
                    'login_per_email_per_minute' => self::int(1, 100),
                    'login_per_email_global_max' => ['sometimes', ...self::int(1, 1000)],
                    'login_per_email_global_window_seconds' => ['sometimes', ...self::int(60, 86400)],
                    'delete_account_max_attempts' => ['sometimes', ...self::int(1, 100)],
                    'delete_account_window_seconds' => ['sometimes', ...self::int(60, 86400)],
                    'invalid_auth_per_minute' => ['sometimes', ...self::int(1, 300)],
                    'max_payload_bytes' => ['sometimes', ...self::int(1024, 5242880)],
                    'measurement_max_future_days' => ['sometimes', ...self::int(0, 30)],
                    'measurement_max_past_days' => ['sometimes', ...self::int(1, 3650)],
                    'requests_per_minute' => self::int(10, 6000),
                    'guest_expensive_per_minute' => ['sometimes', ...self::int(1, 600)],
                ]),
                'API mobilne: włączenie, minimalna wersja aplikacji, limit urządzeń, wygasanie tokenów (dni), limity zapytań (w tym ostrzejszy limit gości na kosztownych trasach), rozmiar żądania i zakres dat pomiarów', $access,
            ],
            self::AnalyticsRetentionMonths => [
                13,
                ['value' => self::int(1, 120)],
                'Telemetria: okres retencji zdarzeń (miesiące)', $tracking,
            ],
        };
    }

    /** @return list<string> */
    private static function int(int $min = 1, int $max = PHP_INT_MAX): array
    {
        return ['required', 'integer', "min:$min", "max:$max"];
    }

    /** @return list<string> */
    private static function cspHostRule(): array
    {
        return ['required', 'string', 'max:255', 'distinct', 'regex:/^(https:\/\/)?(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)+$/i'];
    }

    /**
     * Dokładnie $count dodatnich liczb, ściśle rosnąco.
     *
     * @return array<string, list<mixed>>
     */
    private static function increasing(int $count): array
    {
        $ascending = function (string $attribute, mixed $value, Closure $fail): void {
            $values = array_values((array) $value);
            for ($i = 1; $i < count($values); $i++) {
                if (is_numeric($values[$i]) && is_numeric($values[$i - 1]) && $values[$i] <= $values[$i - 1]) {
                    $fail('Wartości muszą rosnąć.');

                    return;
                }
            }
        };

        return ['value' => ['required', 'array', "size:$count", $ascending], 'value.*' => ['required', 'numeric', 'gt:0']];
    }

    /**
     * @param  list<string>  $item
     * @return array<string, list<string>>
     */
    private static function list(array $item, string ...$extra): array
    {
        return ['value' => ['required', 'array', 'min:1', ...$extra], 'value.*' => [...$item, 'distinct']];
    }

    /**
     * @param  array<string, list<string>>  $fields
     * @return array<string, list<string>>
     */
    private static function obj(array $fields): array
    {
        $rules = ['value' => ['required', 'array']];
        foreach ($fields as $name => $field) {
            $rules["value.$name"] = $field;
        }

        return $rules;
    }

    /**
     * Zakresy {min, maks.} dla podanych nazw (liczby, min nieujemne, maks. nie mniejsze niż min).
     *
     * @param  list<string>  $names
     * @return array<string, list<string>>
     */
    private static function ranges(array $names): array
    {
        $rules = self::obj(array_fill_keys($names, ['required', 'array']));
        foreach ($names as $name) {
            $rules["value.$name.min"] = ['required', 'numeric', 'min:0'];
            $rules["value.$name.max"] = ['required', 'numeric', "gte:value.$name.min"];
        }

        return $rules;
    }

    /** @return array<string, list<string>> */
    private static function minMax(int $lo, int $hi): array
    {
        return self::obj([
            'min' => self::int($lo, $hi),
            'max' => [...self::int($lo, $hi), 'gte:value.min'],
        ]);
    }
}
