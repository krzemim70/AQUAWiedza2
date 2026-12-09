<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\UpdateAccountProfileData;
use App\Models\User;

/** Aktualizuje pola profilu konta (nazwa i opcjonalne miasto) wspólnie dla webu i API. */
class UpdateAccountProfile
{
    public function handle(User $user, UpdateAccountProfileData $data): User
    {
        $attributes = [];

        if ($data->hasName) {
            $attributes['name'] = trim((string) $data->name);
        }

        if ($data->hasCity) {
            $trimmedCity = $data->city !== null ? trim($data->city) : '';
            $attributes['city'] = $trimmedCity !== '' ? $trimmedCity : null;
        }

        if ($attributes !== []) {
            $user->forceFill($attributes)->save();
        }

        return $user->refresh();
    }
}
