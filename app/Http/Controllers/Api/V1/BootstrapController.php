<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\IdentityAccess\Models\Tier;
use App\Domain\IdentityAccess\SocialProviders;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\MobileApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BootstrapController
{
    public function __construct(private Settings $settings) {}

    public function __invoke(Request $request): JsonResponse
    {
        $config = MobileApiContext::config($this->settings);
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');

        /** @var array<string, mixed> $tankLimit */
        $tankLimit = $this->settings->get(SettingKey::TankLimit);
        /** @var array<string, mixed> $planLimit */
        $planLimit = $this->settings->get(SettingKey::PlanLimit);
        /** @var array<string, mixed> $supplies */
        $supplies = $this->settings->get(SettingKey::Supplies);
        /** @var array<string, mixed> $historyDays */
        $historyDays = $this->settings->get(SettingKey::MeasurementHistoryDays);
        /** @var array<string, mixed> $reminderLimit */
        $reminderLimit = $this->settings->get(SettingKey::ReminderLimit);
        /** @var array<string, mixed> $assistantDailyLimit */
        $assistantDailyLimit = $this->settings->get(SettingKey::AssistantDailyLimit);

        return new JsonResponse([
            'data' => [
                'enabled' => (bool) ($config['enabled'] ?? true),
                'min_app_version' => $minAppVersion,
                'consents' => [
                    'version' => (string) $this->settings->get(SettingKey::ConsentVersion),
                    'required_documents' => ['terms', 'privacy', 'adult'],
                ],
                'social_login' => app(SocialProviders::class)->flags(),
                'email_verification_required' => (bool) $this->settings->get(SettingKey::EmailVerificationRequired),
                'password_min_length' => (int) $this->settings->get(SettingKey::PasswordMinLength),
                'plans' => [
                    'free' => [
                        'tier' => Tier::Tank->value,
                        'label' => MobileTokenPolicy::planLabel(Tier::Tank),
                        'tank_limit' => $tankLimit['tank'] ?? 1,
                        'measurement_history_days' => $historyDays['tank'] ?? 30,
                        'reminder_limit' => $reminderLimit['tank'] ?? 3,
                        'plan_limit' => $planLimit['tank'] ?? 1,
                        'supplies_limit' => $supplies['tank'] ?? 5,
                        'assistant_daily_limit' => $assistantDailyLimit['tank'] ?? 3,
                    ],
                    'pro' => [
                        'tier' => Tier::Fishroom->value,
                        'label' => MobileTokenPolicy::planLabel(Tier::Fishroom),
                        'tank_limit' => $tankLimit['fishroom'] ?? null,
                        'measurement_history_days' => $historyDays['fishroom'] ?? null,
                        'reminder_limit' => $reminderLimit['fishroom'] ?? null,
                        'plan_limit' => $planLimit['fishroom'] ?? null,
                        'supplies_limit' => $supplies['fishroom'] ?? null,
                        'assistant_daily_limit' => $assistantDailyLimit['fishroom'] ?? null,
                        'trial_days' => (int) $this->settings->get(SettingKey::ProTrialDays),
                        'price_grosze' => (int) $this->settings->get(SettingKey::FishroomPrice),
                        'currency' => (string) $this->settings->get(SettingKey::FishroomCurrency),
                        'period' => $this->settings->get(SettingKey::FishroomPeriod),
                    ],
                ],
            ],
        ], 200, MobileApiContext::headers($request, $minAppVersion));
    }
}
