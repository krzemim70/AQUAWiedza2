<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\Notifications\Contracts\MobilePushDevices;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Odwołuje wszystkie tokeny dostępu użytkownika (opcjonalnie z zachowaniem bieżącego tokenu) i czyści powiązane tokeny push. */
class RevokeAllMobileDevices
{
    public function __construct(private ?MobilePushDevices $mobilePushDevices = null) {}

    public function handle(User $user, ?int $exceptTokenId = null, string $reason = 'user_request'): int
    {
        return DB::transaction(function () use ($user, $exceptTokenId, $reason): int {
            ($this->mobilePushDevices ?? app(MobilePushDevices::class))->deleteForUser($user->id, $exceptTokenId);

            $query = $user->tokens();
            if ($exceptTokenId !== null) {
                $query->whereKeyNot($exceptTokenId);
            }

            $count = (int) $query->delete();

            if ($reason === 'user_request') {
                activity('mobile_api')
                    ->performedOn($user)
                    ->causedBy($user)
                    ->event('mobile_devices_revoked')
                    ->withProperties([
                        'revoked_count' => $count,
                        'kept_token_id' => $exceptTokenId,
                    ])
                    ->log($exceptTokenId === null
                        ? 'Wylogowano wszystkie urządzenia mobilne.'
                        : 'Wylogowano pozostałe urządzenia mobilne.');
            }

            return $count;
        });
    }
}
