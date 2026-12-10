<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Actions\ListMobilePushDevices;
use App\Domain\Notifications\Actions\RegisterMobilePushDevice;
use App\Domain\Notifications\Actions\UnregisterMobilePushDevice;
use App\Domain\Notifications\Data\MobilePushDeviceData;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Adapter API v1 dla rejestracji i wyrejestrowywania tokenów push urządzeń mobilnych (Expo). */
class PushDeviceApiController
{
    public function index(
        Request $request,
        ListMobilePushDevices $list,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $devices = $list->handle($user);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::PushNotifications,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => $devices
                ->map(static fn (MobilePushDevice $device): array => self::devicePayload($device))
                ->values()
                ->all(),
        ]);
    }

    public function store(
        Request $request,
        RegisterMobilePushDevice $register,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $token = MobileApiContext::token($request);

        /** @var array{expo_token: string, platform: string, device_name: string} $validated */
        $validated = $request->validate([
            'expo_token' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'string', 'max:16'],
            'device_name' => ['required', 'string', 'min:1', 'max:100'],
        ], [
            'expo_token.required' => 'Podaj token push urządzenia Expo.',
            'expo_token.max' => 'Token push urządzenia może mieć najwyżej 255 znaków.',
            'platform.required' => 'Wybierz platformę urządzenia (ios lub android).',
            'device_name.required' => 'Podaj nazwę urządzenia.',
            'device_name.max' => 'Nazwa urządzenia może mieć najwyżej 100 znaków.',
        ]);

        try {
            $device = $register->handle($user, new MobilePushDeviceData(
                expoToken: $validated['expo_token'],
                platform: $validated['platform'],
                deviceName: $validated['device_name'],
                personalAccessTokenId: (int) $token->getKey(),
            ));
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::PushNotifications,
                fallbackMessage: $e->getMessage(),
            );
        }

        $status = $device->wasRecentlyCreated ? 201 : 200;

        return new JsonResponse([
            'data' => self::devicePayload($device),
        ], $status);
    }

    public function destroy(
        Request $request,
        int $device,
        UnregisterMobilePushDevice $unregister,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $unregister->handle($user, $device);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::PushNotifications,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => [
                'id' => $device,
                'deleted' => true,
            ],
        ]);
    }

    public function destroyByToken(
        Request $request,
        UnregisterMobilePushDevice $unregister,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);
        $token = MobileApiContext::token($request);

        /** @var array{expo_token?: string|null} $validated */
        $validated = $request->validate([
            'expo_token' => ['nullable', 'string', 'max:255'],
        ], [
            'expo_token.max' => 'Token push urządzenia może mieć najwyżej 255 znaków.',
        ]);

        try {
            $count = $unregister->handleByToken(
                $user,
                $validated['expo_token'] ?? null,
                (int) $token->getKey(),
            );
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::PushNotifications,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => [
                'deleted_count' => $count,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function devicePayload(MobilePushDevice $device): array
    {
        return [
            'id' => (int) $device->id,
            'expo_token' => $device->expo_token,
            'platform' => $device->platform->value,
            'device_name' => $device->device_name,
            'last_used_at' => MobileAquariumPayload::isoUtc($device->last_used_at),
            'created_at' => MobileAquariumPayload::isoUtc($device->created_at),
            'updated_at' => MobileAquariumPayload::isoUtc($device->updated_at),
        ];
    }
}
