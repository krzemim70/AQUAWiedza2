<?php

namespace App\Domain\Shops\Policies;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia do zarządzania metodami wysyłki placówek: wyłącznie niezawieszony właściciel sklepu. */
class ShippingMethodPolicy
{
    public function __construct(private Access $access) {}

    public function manage(User $actor, Shop $shop): Response
    {
        if ($actor->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if (! $this->access->isOwner($actor, $shop->id)) {
            return Response::deny('Zarządzanie metodami wysyłki wymaga uprawnień właściciela sklepu.');
        }

        return Response::allow();
    }

    public function update(User $actor, ShippingMethod $method): Response
    {
        if ($actor->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if (! $this->access->isOwner($actor, $method->shop_id)) {
            return Response::deny('Zarządzanie metodami wysyłki wymaga uprawnień właściciela sklepu.');
        }

        return Response::allow();
    }

    public function delete(User $actor, ShippingMethod $method): Response
    {
        return $this->update($actor, $method);
    }
}
