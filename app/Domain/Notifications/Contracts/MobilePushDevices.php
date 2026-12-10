<?php

namespace App\Domain\Notifications\Contracts;

use App\Domain\Notifications\Models\MobilePushDevice;

/** Kontrakt modułu Notifications do sprawdzania i czyszczenia tokenów push urządzeń mobilnych. */
class MobilePushDevices
{
    public function hasAnyFor(int $userId): bool
    {
        return MobilePushDevice::where('user_id', $userId)->exists();
    }

    public function countFor(int $userId): int
    {
        return MobilePushDevice::where('user_id', $userId)->count();
    }

    /**
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function userIdsWithDevices(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(array_map(
            'intval',
            MobilePushDevice::whereIn('user_id', $userIds)->distinct()->pluck('user_id')->all(),
        ));
    }

    public function deleteForToken(int $personalAccessTokenId): int
    {
        return (int) MobilePushDevice::where('personal_access_token_id', $personalAccessTokenId)->delete();
    }

    public function deleteForUser(int $userId, ?int $exceptPersonalAccessTokenId = null): int
    {
        $query = MobilePushDevice::where('user_id', $userId);
        if ($exceptPersonalAccessTokenId !== null) {
            $query->where(static function ($builder) use ($exceptPersonalAccessTokenId): void {
                $builder->whereNull('personal_access_token_id')
                    ->orWhere('personal_access_token_id', '!=', $exceptPersonalAccessTokenId);
            });
        }

        return (int) $query->delete();
    }
}
