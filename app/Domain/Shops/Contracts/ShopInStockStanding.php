<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Actions\EvaluateShopInStockStanding;
use App\Domain\Shops\Data\InStockStandingData;
use App\Domain\Shops\Models\Shop;
use DateTimeInterface;

/**
 * Kontrakt odczytu wskaźnika anulowań zamówień „Na stanie” oraz listy sklepów z zawieszonym statusem
 * (dla innych modułów i panelu operatora bez bezpośrednich zapytań SQL do cudzych tabel).
 */
class ShopInStockStanding
{
    public function __construct(private EvaluateShopInStockStanding $evaluator) {}

    public function forShop(int $shopId, ?DateTimeInterface $at = null): InStockStandingData
    {
        $shop = Shop::findOrFail($shopId);

        return $this->evaluator->inspect($shop, $at);
    }

    /**
     * Sklepy z aktywnym zawieszeniem statusu ofert „Na stanie” (do przeglądu operatora).
     *
     * @return list<InStockStandingData>
     */
    public function suspendedShops(int $limit = 100, ?DateTimeInterface $at = null): array
    {
        $shops = Shop::query()
            ->whereNotNull('in_stock_suspended_at')
            ->orderByDesc('in_stock_suspended_at')
            ->limit(max(1, min($limit, 500)))
            ->get();

        return $shops
            ->map(fn (Shop $shop): InStockStandingData => $this->evaluator->inspect($shop, $at))
            ->values()
            ->all();
    }
}
