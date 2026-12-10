<?php

use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingChanged;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Settings\SettingVersion;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

function version(SettingKey $key, mixed $value, string $from): void
{
    SettingVersion::create(['key' => $key->value, 'value' => $value, 'effective_from' => $from, 'reason' => 'test']);
}

function change(mixed $value, SettingKey $key = SettingKey::FishroomPrice, ?Carbon $from = null, string $reason = 'powód'): SettingVersion
{
    return app(ChangeSetting::class)->handle(new ChangeSettingData(User::factory()->create(), $key, $value, $reason, $from));
}

describe('Settings::get', function () {
    beforeEach(fn () => Carbon::setTestNow('2026-06-01 12:00:00'));
    afterEach(fn () => Carbon::setTestNow());

    it('returns default without rows', function () {
        expect(app(Settings::class)->get(SettingKey::FishroomPrice))->toBe(1900);
    });

    it('returns the latest effective row and ignores future ones', function () {
        version(SettingKey::FishroomPrice, 60, '2026-01-01 00:00:00');
        version(SettingKey::FishroomPrice, 45, '2026-05-01 00:00:00');
        version(SettingKey::FishroomPrice, 10, '2026-07-01 00:00:00');

        expect(app(Settings::class)->get(SettingKey::FishroomPrice))->toBe(45);
    });

    it('returns the historic value with $at', function () {
        version(SettingKey::FishroomPrice, 60, '2026-01-01 00:00:00');
        version(SettingKey::FishroomPrice, 45, '2026-05-01 00:00:00');
        $s = app(Settings::class);

        expect($s->get(SettingKey::FishroomPrice, Carbon::parse('2026-03-01')))->toBe(60)
            ->and($s->get(SettingKey::FishroomPrice, Carbon::parse('2025-01-01')))->toBe(1900);
    });

    it('returns expected defaults for stage Teraz keys', function (SettingKey $key, mixed $expected) {
        expect(app(Settings::class)->get($key))->toBe($expected);
    })->with([
        'supplies' => [SettingKey::Supplies, ['tank' => 5, 'fishroom' => null, 'low_stock_lead_days' => 14]],
        'pro_trial_days' => [SettingKey::ProTrialDays, 14],
        'measurement_history_days' => [SettingKey::MeasurementHistoryDays, ['tank' => 30, 'fishroom' => null]],
        'reminder_limit' => [SettingKey::ReminderLimit, ['tank' => 3, 'fishroom' => null]],
        'assistant_daily_limit' => [SettingKey::AssistantDailyLimit, ['tank' => 3, 'fishroom' => null]],
        'push' => [SettingKey::PushNotifications, ['enabled' => true, 'reminder_hour' => 8, 'low_stock_default' => false]],
        'trends' => [SettingKey::MeasurementTrends, ['min_points' => 3, 'windows_days' => [7, 30, 90]]],
        'together' => [SettingKey::TogetherSpeciesLimits, ['min' => 2, 'max' => 8]],
        'catalog_sources' => [SettingKey::CatalogSpecSources, ['catalog_quote', 'manufacturer_label', 'literature']],
        'shop_order_deadlines' => [SettingKey::ShopOrderDeadlines, ['decision_hours' => 24, 'customer_adjustment_hours' => 12, 'pickup_hours' => 48, 'payment_hours' => 24]],
        'shop_payment_modes' => [SettingKey::ShopPaymentModes, ['allowed_modes' => ['at_pickup'], 'default_mode' => 'at_pickup', 'online_timing' => 'after_confirm']],
        'shop_billing' => [SettingKey::ShopBilling, [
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
        ]],
        'shop_terms_notice_days' => [SettingKey::ShopTermsNoticeDays, 15],
        'shop_in_stock_policy' => [SettingKey::ShopInStockPolicy, [
            'integration_freshness_minutes' => 15,
            'checkout_payment_minutes' => 15,
            'paid_pickup_hours' => 48,
            'auto_expire_paid_ready' => false,
            'payout_hold_until_pickup' => false,
            'allow_shop_disable_at_pickup' => true,
            'cancel_rate_window_days' => 30,
            'cancel_rate_max_bps' => 500,
            'cancel_rate_min_orders' => 10,
        ]],
        'shop_integration_api' => [SettingKey::ShopIntegrationApi, [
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
        ]],
        'mobile_api' => [SettingKey::MobileApi, [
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
        ]],
    ]);
});

it('every default passes its own rules', function (SettingKey $key) {
    expect(validator(['value' => $key->default()], $key->rules())->errors()->all())->toBe([]);
})->with(SettingKey::cases());

describe('ChangeSetting', function () {
    it('is forbidden without the gate', function () {
        change(1);
    })->throws(AuthorizationException::class);

    describe('with the gate', function () {
        beforeEach(fn () => Gate::define('manage-settings', fn () => true));

        it('rejects wrong type and range', function () {
            expect(fn () => change('abc'))->toThrow(ValidationException::class)
                ->and(fn () => change(0))->toThrow(ValidationException::class)
                ->and(fn () => change(['min' => 10, 'max' => 5], SettingKey::TankVolume))->toThrow(ValidationException::class);
        });

        it('requires four strictly increasing positive Redfield zone edges', function () {
            $edges = fn ($v) => fn () => change($v, SettingKey::RedfieldZoneEdges);

            expect($edges([1, 2, 3, 4]))->not->toThrow(ValidationException::class)
                ->and($edges([1, 2, 3]))->toThrow(ValidationException::class)
                ->and($edges([1, 2, 3, 4, 5]))->toThrow(ValidationException::class)
                ->and($edges([5, 5, 10, 20]))->toThrow(ValidationException::class)
                ->and($edges([5, 4, 10, 20]))->toThrow(ValidationException::class)
                ->and($edges([0, 1, 2, 3]))->toThrow(ValidationException::class);
        });

        it('requires a reason and rejects the past', function () {
            expect(fn () => change(30, reason: ''))->toThrow(ValidationException::class)
                ->and(fn () => change(30, from: now()->subMinutes(5)))->toThrow(ValidationException::class);
        });

        it('writes the row and the activity log', function () {
            $v = change(30);

            expect(SettingVersion::count())->toBe(1)
                ->and(app(Settings::class)->get(SettingKey::FishroomPrice))->toBe(30);
            $log = Activity::first();
            expect($log->subject_id)->toBe($v->id)
                ->and($log->properties['old'])->toBe(1900)
                ->and($log->properties['new'])->toBe(30);
        });

        it('dispatches SettingChanged only after commit', function () {
            $count = 0;
            Event::listen(SettingChanged::class, function () use (&$count) {
                $count++;
            });

            try {
                DB::transaction(function () {
                    change(30);
                    throw new RuntimeException('rollback');
                });
            } catch (RuntimeException) {
            }
            expect($count)->toBe(0);

            change(31);
            expect($count)->toBe(1);
        });

        it('rejects online payment modes in stage I and P2B notice shorter than 15 days', function () {
            expect(fn () => change(
                ['allowed_modes' => ['at_pickup', 'online'], 'default_mode' => 'at_pickup', 'online_timing' => 'after_confirm'],
                SettingKey::ShopPaymentModes,
            ))->toThrow(ValidationException::class)
                ->and(fn () => change(
                    ['allowed_modes' => ['at_pickup'], 'default_mode' => 'online', 'online_timing' => 'after_confirm'],
                    SettingKey::ShopPaymentModes,
                ))->toThrow(ValidationException::class)
                ->and(fn () => change(14, SettingKey::ShopTermsNoticeDays))->toThrow(ValidationException::class);
        });

        it('validates and versions ShopBilling, ShopInStockPolicy and ShopDpaTerms over time', function () {
            Carbon::setTestNow('2026-06-01 12:00:00');
            $settings = app(Settings::class);

            expect($settings->get(SettingKey::ShopDpaTerms)['version'])->toBe('1.0')
                ->and($settings->get(SettingKey::ShopDpaTerms)['body'])->toContain('projekt do weryfikacji prawnika');

            $billingV2 = [
                ...SettingKey::ShopBilling->default(),
                'pilot_free' => false,
                'trial_days' => 30,
                'grace_days' => 7,
                'export_only_days' => 60,
            ];
            change($billingV2, SettingKey::ShopBilling, now()->addDays(5), 'koniec pilota');

            $policyV2 = [
                ...SettingKey::ShopInStockPolicy->default(),
                'integration_freshness_minutes' => 30,
                'cancel_rate_max_bps' => 300,
            ];
            change($policyV2, SettingKey::ShopInStockPolicy, now()->addDays(5), 'zaostrzenie progu');

            $dpaV2 = [
                'version' => '2.0',
                'title' => 'Umowa powierzenia przetwarzania danych osobowych (art. 28 RODO)',
                'summary' => 'Aktualizacja listy podmiotów przetwarzających.',
                'body' => str_repeat('Treść zaktualizowanej umowy powierzenia danych. ', 3),
            ];
            change($dpaV2, SettingKey::ShopDpaTerms, now()->addDays(15), 'nowa wersja RODO');

            expect($settings->get(SettingKey::ShopBilling, now()->addDay())['pilot_free'])->toBeTrue()
                ->and($settings->get(SettingKey::ShopBilling, now()->addDays(6))['pilot_free'])->toBeFalse()
                ->and($settings->get(SettingKey::ShopBilling, now()->addDays(6))['trial_days'])->toBe(30)
                ->and($settings->get(SettingKey::ShopInStockPolicy, now()->addDay())['integration_freshness_minutes'])->toBe(15)
                ->and($settings->get(SettingKey::ShopInStockPolicy, now()->addDays(6))['integration_freshness_minutes'])->toBe(30)
                ->and($settings->get(SettingKey::ShopDpaTerms, now()->addDays(6))['version'])->toBe('1.0')
                ->and($settings->get(SettingKey::ShopDpaTerms, now()->addDays(16))['version'])->toBe('2.0');

            $badPlans = SettingKey::ShopBilling->default();
            $badPlans['plans'][1]['code'] = $badPlans['plans'][0]['code'];
            expect(fn () => change($badPlans, SettingKey::ShopBilling))->toThrow(ValidationException::class);

            $badPolicy = SettingKey::ShopInStockPolicy->default();
            $badPolicy['checkout_payment_minutes'] = 1;
            expect(fn () => change($badPolicy, SettingKey::ShopInStockPolicy))->toThrow(ValidationException::class);

            $badDpa = $dpaV2;
            $badDpa['version'] = 'bad version!';
            expect(fn () => change($badDpa, SettingKey::ShopDpaTerms))->toThrow(ValidationException::class);

            $badApi = SettingKey::ShopIntegrationApi->default();
            $badApi['webhook_timeout_seconds'] = 60;
            expect(fn () => change($badApi, SettingKey::ShopIntegrationApi))->toThrow(ValidationException::class);

            $badApi2 = SettingKey::ShopIntegrationApi->default();
            $badApi2['max_tokens_per_shop'] = 0;
            expect(fn () => change($badApi2, SettingKey::ShopIntegrationApi))->toThrow(ValidationException::class);

            $mobileV2 = [
                ...SettingKey::MobileApi->default(),
                'min_app_version' => '1.2.0',
                'max_devices_per_user' => 3,
                'idle_days' => 30,
                'max_age_days' => 180,
            ];
            change($mobileV2, SettingKey::MobileApi, now()->addDays(5), 'aktualizacja limitów API mobilnego');
            expect($settings->get(SettingKey::MobileApi, now()->addDay())['max_devices_per_user'])->toBe(5)
                ->and($settings->get(SettingKey::MobileApi, now()->addDays(6))['max_devices_per_user'])->toBe(3)
                ->and($settings->get(SettingKey::MobileApi, now()->addDays(6))['min_app_version'])->toBe('1.2.0');

            $badMobileVersion = SettingKey::MobileApi->default();
            $badMobileVersion['min_app_version'] = 'v1-beta';
            expect(fn () => change($badMobileVersion, SettingKey::MobileApi))->toThrow(ValidationException::class);

            $badMobileDays = SettingKey::MobileApi->default();
            $badMobileDays['idle_days'] = 90;
            $badMobileDays['max_age_days'] = 30;
            expect(fn () => change($badMobileDays, SettingKey::MobileApi))->toThrow(ValidationException::class);

            Carbon::setTestNow();
        });
    });
});
