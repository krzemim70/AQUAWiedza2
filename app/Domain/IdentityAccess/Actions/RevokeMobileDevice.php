<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** Odwołuje pojedynczy token urządzenia należący wyłącznie do wskazanego użytkownika. */
class RevokeMobileDevice
{
    public function handle(User $user, int $tokenId): bool
    {
        return DB::transaction(function () use ($user, $tokenId): bool {
            $token = $user->tokens()->whereKey($tokenId)->first();
            if (! $token instanceof PersonalAccessToken || ! MobileTokenPolicy::isMobileToken($token)) {
                return false;
            }

            $deviceName = (string) $token->name;
            $token->delete();

            activity('mobile_api')
                ->performedOn($user)
                ->causedBy($user)
                ->event('mobile_device_revoked')
                ->withProperties([
                    'token_id' => $tokenId,
                    'device_name' => $deviceName,
                ])
                ->log('Wylogowano urządzenie mobilne.');

            return true;
        });
    }
}
