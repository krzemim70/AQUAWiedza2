<?php

namespace App\Domain\Shops\Policies;

use App\Domain\Shops\Models\CityShopAlert;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia do zapisu i usuwania próśb o powiadomienie o nowym sklepie w mieście. */
class CityShopAlertPolicy
{
    public function create(User $user): Response
    {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        return Response::allow();
    }

    public function delete(User $user, CityShopAlert $alert): Response
    {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if ($alert->user_id !== $user->id) {
            return Response::deny('Nie możesz usunąć cudzej prośby o powiadomienie.');
        }

        return Response::allow();
    }
}
