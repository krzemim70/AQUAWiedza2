<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Data\LastPurchase;
use App\Domain\Shops\Models\OrderState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Odczyt historii własnych odebranych zakupów użytkownika dla modułu zapasów, alertów i karty produktu. */
class CustomerPurchases
{
    /**
     * Zwraca ostatnio kupioną (odebraną) pozycję dla każdego wskazanego rekordu katalogu.
     *
     * @param  list<string>  $catalogIds
     * @return array<string, LastPurchase> klucz: catalog_id
     */
    public function lastPurchasedForUser(int $userId, Area $area, array $catalogIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => trim($id), $catalogIds),
            static fn (string $id): bool => $id !== '',
        )));
        if ($userId <= 0 || $ids === []) {
            return [];
        }

        $rows = DB::table('shop_order_items')
            ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_items.order_id')
            ->join('shops', 'shops.id', '=', 'shop_orders.shop_id')
            ->where('shop_orders.user_id', $userId)
            ->where('shop_orders.state', OrderState::PickedUp->value)
            ->where('shop_order_items.area', $area->value)
            ->whereIn('shop_order_items.legacy_id', $ids)
            ->whereRaw('COALESCE(shop_order_items.qty_confirmed, shop_order_items.qty) > shop_order_items.refunded_qty')
            ->orderByDesc(DB::raw('COALESCE(shop_orders.finished_at, shop_orders.created_at)'))
            ->orderByDesc('shop_order_items.id')
            ->get([
                'shop_orders.id as order_id',
                'shop_order_items.id as order_item_id',
                'shop_order_items.offer_id',
                'shop_orders.shop_id',
                'shops.name as shop_name',
                'shop_order_items.legacy_id',
                'shop_order_items.variant',
                'shop_order_items.price_grosze',
                'shop_orders.finished_at',
                'shop_orders.created_at',
            ]);

        /** @var array<string, LastPurchase> $result */
        $result = [];
        foreach ($rows as $row) {
            $catalogId = (string) $row->legacy_id;
            if (isset($result[$catalogId])) {
                continue;
            }

            $rawDate = $row->finished_at ?? $row->created_at;
            $purchasedAt = $rawDate !== null
                ? CarbonImmutable::parse((string) $rawDate, 'UTC')
                : CarbonImmutable::now('UTC');

            $result[$catalogId] = new LastPurchase(
                orderId: (int) $row->order_id,
                orderItemId: (int) $row->order_item_id,
                offerId: (int) $row->offer_id,
                shopId: (int) $row->shop_id,
                shopName: (string) $row->shop_name,
                catalogId: $catalogId,
                variant: (string) $row->variant,
                priceGrosze: (int) $row->price_grosze,
                purchasedAt: $purchasedAt,
            );
        }

        return $result;
    }
}
