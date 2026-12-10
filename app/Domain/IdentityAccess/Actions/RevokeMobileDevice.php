<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\Notifications\Contracts\MobilePushDevices;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** Odwołuje pojedynczy token urządzenia należący wyłącznie do wskazanego użytkownika i czyści powiązane tokeny push. */
class RevokeMobileDevice
{
    public function __construct(private ?MobilePushDevices $mobilePushDevices = null) {}

    public function handle(User $user, int $tokenId): bool
    {
        return DB::transaction(function () use ($user, $tokenId): bool {
            $token = $user->tokens()->whereKey($tokenId)->first();
            if (! $token instanceof PersonalAccessToken || ! MobileTokenPolicy::isMobileToken($token)) {
                return false;
            }

            $deviceName = (string) $token->name;
            ($this->mobilePushDevices ?? app(MobilePushDevices::class))->deleteForToken($tokenId);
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
