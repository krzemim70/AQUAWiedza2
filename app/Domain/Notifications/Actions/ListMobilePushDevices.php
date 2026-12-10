<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\Notifications\Models\MobilePushDevice;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/** Lista zarejestrowanych urządzeń push bieżącego użytkownika. */
class ListMobilePushDevices
{
    /** @return Collection<int, MobilePushDevice> */
    public function handle(User $actor): Collection
    {
        Gate::forUser($actor)->authorize('viewAny', MobilePushDevice::class);

        return MobilePushDevice::ownedBy($actor)
            ->orderBy('id')
            ->get();
    }
}
