<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\CreateTank;
use App\Domain\Aquarium\Actions\DeleteTank;
use App\Domain\Aquarium\Actions\UpdateTank;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TankApiController
{
    public function index(
        Request $request,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Settings $settings,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $aquariumAccess->authorize($user, Feature::TankView);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankView,
                fallbackMessage: $e->getMessage(),
            );
        }

        $tanks = Tank::ownedBy($user)->with('latestMeasurement')->orderBy('id')->get();
        /** @var array<string, int|null> $limits */
        $limits = $settings->get(SettingKey::TankLimit);
        $tankCount = $tanks->count();
        $addDecision = $resolveAccess->handle($user, Feature::TankAdd, ['tank_count' => $tankCount]);

        return new JsonResponse([
            'data' => $tanks
                ->map(static function (Tank $tank) use ($user): array {
                    $updateResponse = Gate::forUser($user)->inspect('update', $tank);

                    return MobileAquariumPayload::tankSummary(
                        $tank,
                        ! $updateResponse->allowed(),
                        $updateResponse->message(),
                    );
                })
                ->values()
                ->all(),
            'meta' => [
                'tank_count' => $tankCount,
                'tank_limit' => $limits[$user->tier()->value] ?? null,
                'can_add' => $addDecision->allowed,
            ],
        ]);
    }

    public function store(
        Request $request,
        CreateTank $createTank,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $payload = $request->all();
        $hasVolume = array_key_exists('volume_liters', $payload);

        $data = new TankData(
            name: $this->stringInput($payload['name'] ?? null),
            type: $this->stringInput($payload['type'] ?? null),
            sizeBand: $this->stringInput($payload['size_band'] ?? null),
            fishSizeBand: $this->nullableStringInput($payload['fish_size_band'] ?? null),
            tempBand: $this->nullableStringInput($payload['temp_band'] ?? null),
            phBand: $this->nullableStringInput($payload['ph_band'] ?? null),
            notes: $this->nullableStringInput($payload['notes'] ?? null),
            volumeLiters: $hasVolume ? $this->volumeInput($payload['volume_liters']) : null,
            hasVolumeLiters: $hasVolume,
        );

        try {
            $tank = $createTank->handle($user, $data);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankAdd,
                ['tank_count' => Tank::ownedBy($user)->count()],
                $e->getMessage(),
            );
        }

        $tank->load(['latestMeasurement', 'livestock', 'equipment']);

        return new JsonResponse([
            'data' => MobileAquariumPayload::tankDetail($tank, $catalog),
        ], 201);
    }

    public function show(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $model = $aquariumAccess->tank($user, $tank, Feature::TankView);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankView,
                fallbackMessage: $e->getMessage(),
            );
        }

        $model->load(['latestMeasurement', 'livestock', 'equipment']);
        $updateResponse = Gate::forUser($user)->inspect('update', $model);

        return new JsonResponse([
            'data' => MobileAquariumPayload::tankDetail(
                $model,
                $catalog,
                ! $updateResponse->allowed(),
                $updateResponse->message(),
            ),
        ]);
    }

    public function update(
        Request $request,
        int $tank,
        Access $aquariumAccess,
        UpdateTank $updateTank,
        ResolveAccess $resolveAccess,
        Catalog $catalog,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $existing = $aquariumAccess->tank($user, $tank, Feature::TankView);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankView,
                fallbackMessage: $e->getMessage(),
            );
        }

        $payload = $request->all();
        $hasVolume = array_key_exists('volume_liters', $payload);
        $volumeInput = $hasVolume ? $this->volumeInput($payload['volume_liters']) : null;
        $hasNonEmptyVolume = $volumeInput !== null && (! is_string($volumeInput) || trim($volumeInput) !== '');

        $sizeBand = match (true) {
            array_key_exists('size_band', $payload) => $this->stringInput($payload['size_band']),
            $hasVolume && $hasNonEmptyVolume => '',
            default => $existing->size_band !== null ? $existing->size_band->value : '',
        };

        $data = new TankData(
            name: array_key_exists('name', $payload) ? $this->stringInput($payload['name']) : $existing->name,
            type: array_key_exists('type', $payload) ? $this->stringInput($payload['type']) : $existing->type->value,
            sizeBand: $sizeBand,
            fishSizeBand: array_key_exists('fish_size_band', $payload)
                ? $this->nullableStringInput($payload['fish_size_band'])
                : $existing->fish_size_band?->value,
            tempBand: array_key_exists('temp_band', $payload)
                ? $this->nullableStringInput($payload['temp_band'])
                : $existing->temp_band?->value,
            phBand: array_key_exists('ph_band', $payload)
                ? $this->nullableStringInput($payload['ph_band'])
                : $existing->ph_band?->value,
            notes: array_key_exists('notes', $payload)
                ? $this->nullableStringInput($payload['notes'])
                : $existing->notes,
            volumeLiters: $volumeInput,
            hasVolumeLiters: $hasVolume,
        );

        try {
            $updated = $updateTank->handle($user, $tank, $data);
        } catch (AuthorizationException $e) {
            if ($aquariumAccess->allows($user, Feature::TankView) && $aquariumAccess->isTankReadOnly($user, $existing)) {
                return ApiError::response($request, 403, 'tank_read_only', $e->getMessage());
            }

            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankView,
                fallbackMessage: $e->getMessage(),
            );
        }

        $updated->load(['latestMeasurement', 'livestock', 'equipment']);

        return new JsonResponse([
            'data' => MobileAquariumPayload::tankDetail($updated, $catalog),
        ]);
    }

    public function destroy(
        Request $request,
        int $tank,
        DeleteTank $deleteTank,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $deleteTank->handle($user, $tank);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::TankView,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    private function stringInput(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    private function nullableStringInput(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        return '__invalid__';
    }

    private function volumeInput(mixed $value): int|float|string|null
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        return '__invalid__';
    }
}
