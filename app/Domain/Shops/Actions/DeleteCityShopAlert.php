<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\CityShopAlert;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Usuwa prośbę użytkownika o powiadomienie o nowym sklepie w mieście. */
class DeleteCityShopAlert
{
    public function handle(User $actor, CityShopAlert $alert): void
    {
        Gate::forUser($actor)->authorize('delete', $alert);

        $alert->delete();
    }
}
