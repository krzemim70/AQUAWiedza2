<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\DeleteAccount;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Actions\UpdateAccountProfile;
use App\Domain\IdentityAccess\Data\UpdateAccountProfileData;
use App\Domain\IdentityAccess\Models\Feature;
use App\Http\Api\MobileApiContext;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController
{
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

        /** @var array{current_password: string} $validated */
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
        ], [
            'current_password.required' => 'Podaj obecne hasło.',
        ]);

        $deleteAccount->handle($user, $validated['current_password']);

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

        return [
            ...MobileApiContext::userPayload($user, $consents->current($user)),
            'permissions' => $permissions,
        ];
    }
}
