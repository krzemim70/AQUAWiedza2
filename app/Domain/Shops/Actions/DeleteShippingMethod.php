<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Policies\ShippingMethodPolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Usuwa metodę wysyłki kurierskiej przy placówce sklepu (historyczne zamówienia zachowują migawkę nazwy). */
class DeleteShippingMethod
{
    public function __construct(private ShippingMethodPolicy $policy) {}

    public function handle(User $actor, ShippingMethod $method): void
    {
        $decision = $this->policy->delete($actor, $method);
        if ($decision->denied()) {
            throw new AuthorizationException($decision->message() ?? 'Brak uprawnień do usunięcia metody wysyłki.');
        }

        DB::transaction(static function () use ($method): void {
            $locked = ShippingMethod::lockForUpdate()->find($method->id);
            if ($locked !== null) {
                $locked->delete();
            }
        });
    }
}
