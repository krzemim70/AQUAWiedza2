<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopBackofficeDecision;
use App\Domain\Shops\Models\Shop;
use App\Models\User;

/** Kontrakt odczytu uprawnień zaplecza „Sklep i Magazyn” dla IdentityAccess/ResolveAccess. */
class ShopBackofficeAccess
{
    public function __construct(private Access $access) {}

    public function decide(User $actor, int $shopId, bool $write): ShopBackofficeDecision
    {
        $shop = Shop::find($shopId);
        if ($shop === null) {
            return new ShopBackofficeDecision(false, 'shop_not_found', 'Nie znaleziono sklepu.');
        }

        return $this->access->evaluateBackoffice($shop, $write, $actor);
    }
}
