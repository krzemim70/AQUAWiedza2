<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\Notifications\Models\MobilePushDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Wyrejestrowuje własne urządzenie push użytkownika (po ID, tokenie Expo albo bieżącym tokenie API). */
class UnregisterMobilePushDevice
{
    public function handle(User $actor, int $deviceId): void
    {
        $device = MobilePushDevice::ownedBy($actor)->findOrFail($deviceId);
        Gate::forUser($actor)->authorize('delete', $device);

        DB::transaction(static function () use ($device): void {
            $device->delete();
        });
    }

    public function handleByToken(User $actor, ?string $expoToken = null, ?int $personalAccessTokenId = null): int
    {
        Gate::forUser($actor)->authorize('viewAny', MobilePushDevice::class);

        $trimmed = $expoToken !== null ? trim($expoToken) : '';
        if ($trimmed !== '') {
            Validator::make(
                ['expo_token' => $trimmed],
                ['expo_token' => ['required', 'string', 'max:255']],
                ['expo_token.max' => 'Token push urządzenia może mieć najwyżej 255 znaków.'],
            )->validate();

            return (int) MobilePushDevice::ownedBy($actor)
                ->where('token_hash', MobilePushDevice::hashToken($trimmed))
                ->delete();
        }

        if ($personalAccessTokenId !== null) {
            return (int) MobilePushDevice::ownedBy($actor)
                ->where('personal_access_token_id', $personalAccessTokenId)
                ->delete();
        }

        return 0;
    }
}
