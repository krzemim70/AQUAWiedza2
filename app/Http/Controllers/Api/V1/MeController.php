<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Advisor\Actions\ParseAssistantQuery;
use App\Domain\Aquarium\Access;
use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\DeleteAccount;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Actions\UpdateAccountProfile;
use App\Domain\IdentityAccess\Data\UpdateAccountProfileData;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class MeController
{
    public function __construct(private Settings $settings) {}

    public function show(Request $request, ResolveAccess $access, AcceptConsents $consents): JsonResponse
    {
        $user = MobileApiContext::user($request);

        return new JsonResponse([
            'data' => $this->profilePayload($user, $access, $consents),
        ]);
    }

    public function update(
        Request $request,
        ResolveAccess $access,
        AcceptConsents $consents,
        UpdateAccountProfile $updateProfile,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        /** @var array{name?: string, city?: string|null} $validated */
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'city' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $updated = $updateProfile->handle($user, new UpdateAccountProfileData(
            hasName: array_key_exists('name', $validated),
            name: $validated['name'] ?? null,
            hasCity: array_key_exists('city', $validated),
            city: $validated['city'] ?? null,
        ));

        return new JsonResponse([
            'data' => $this->profilePayload($updated, $access, $consents),
        ]);
    }

    public function destroy(Request $request, DeleteAccount $deleteAccount): JsonResponse
    {
        $user = MobileApiContext::user($request);
        $config = MobileApiContext::config($this->settings);
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');
        $maxAttempts = max(1, (int) ($config['delete_account_max_attempts'] ?? 5));
        $windowSeconds = max(1, (int) ($config['delete_account_window_seconds'] ?? 900));
        $key = 'mobile-api:delete-account:user:'.hash_hmac('sha256', (string) $user->id, (string) config('app.key'));

        if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            return ApiError::response(
                $request,
                429,
                'rate_limit_exceeded',
                'Zbyt wiele prób usunięcia konta. Spróbuj ponownie później.',
                headers: [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $maxAttempts,
                    'X-RateLimit-Remaining' => '0',
                    'X-Min-App-Version' => $minAppVersion,
                ],
            );
        }

        /** @var array{current_password: string} $validated */
        $validated = $request->validate([
            'current_password' => ['required', 'string', 'max:1024'],
        ], [
            'current_password.required' => 'Podaj obecne hasło.',
        ]);

        RateLimiter::hit($key, $windowSeconds);

        $deleteAccount->handle($user, $validated['current_password']);

        RateLimiter::clear($key);

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    /** @return array<string, mixed> */
    private function profilePayload(User $user, ResolveAccess $access, AcceptConsents $consents): array
    {
        $features = [
            Feature::TankView,
            Feature::TankAdd,
            Feature::CompatibilityCheck,
            Feature::MeasurementWrite,
            Feature::MeasurementHistory,
            Feature::MeasurementTrends,
            Feature::WaterHints,
            Feature::Reminders,
            Feature::ReminderSuggestions,
            Feature::Journal,
            Feature::AssistantQuery,
            Feature::TankSupplies,
            Feature::TankPlan,
            Feature::GuidedAdvisor,
            Feature::ShopCart,
            Feature::RecordWatch,
            Feature::PushNotifications,
            Feature::OwnData,
            Feature::DeleteAccount,
        ];

        $permissions = [];
        foreach ($features as $feature) {
            $permissions[$feature->value] = $access->handle($user, $feature)->allowed;
        }

        $aquariumAccess = app(Access::class);
        $assistantQuota = app(ParseAssistantQuery::class)->quotaFor($user);
        $trialStatus = app(GetProTrialStatus::class)->handle($user);

        return [
            ...MobileApiContext::userPayload($user, $consents->current($user)),
            'permissions' => $permissions,
            'trial' => ProTrialApiController::trialPayload($trialStatus),
            'limits' => [
                'tank_limit' => $aquariumAccess->tankLimit($user),
                'measurement_history_days' => $aquariumAccess->measurementHistoryDays($user),
                'reminder_limit' => $aquariumAccess->reminderLimit($user),
                'supplies_limit' => $aquariumAccess->supplyLimit($user),
                'plan_limit' => $aquariumAccess->planLimit($user),
                'assistant_daily_limit' => $assistantQuota->limit,
                'assistant_daily_used' => $assistantQuota->used,
                'assistant_daily_remaining' => $assistantQuota->remaining,
            ],
        ];
    }
}
