<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Data\StockItemByCodeResult;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Wyszukuje pozycję kartoteki magazynowej sklepu po kodzie `ean` lub wewnętrznym `internal_ean13` (`29...`)
 * wraz z powiązanymi ofertami dla publicznego API sklepu.
 */
class FindStockItemByCode
{
    public function handle(ShopApiActor $actor, Shop $shop, string $rawCode, ?int $locationId = null): ?StockItemByCodeResult
    {
        if ($actor->shopId !== $shop->id) {
            throw new AuthorizationException('Token API nie należy do tego sklepu.');
        }

        $code = trim($rawCode);
        if ($code === '') {
            return null;
        }

        $item = null;
        $matchedBy = 'ean';

        $parsedId = EanNumber::parseStockItemId($code);
        if ($parsedId !== null) {
            $internalQuery = StockItem::query()
                ->where('shop_id', $shop->id)
                ->whereKey($parsedId)
                ->where('internal_ean13', $code);

            if ($locationId !== null) {
                $internalQuery->where('location_id', $locationId);
            }

            $item = $internalQuery->first();

            if ($item !== null) {
                $matchedBy = 'internal_ean13';
            }
        }

        if ($item === null) {
            $fallbackQuery = StockItem::query()
                ->where('shop_id', $shop->id)
                ->where(static function ($q) use ($code): void {
                    $q->where('internal_ean13', $code)
                        ->orWhere('ean', $code);
                });

            if ($locationId !== null) {
                $fallbackQuery->where('location_id', $locationId);
            }

            $item = $fallbackQuery
                ->orderByDesc('active')
                ->orderBy('id')
                ->first();

            if ($item === null) {
                return null;
            }

            $matchedBy = $item->internal_ean13 === $code ? 'internal_ean13' : 'ean';
        }

        $offers = Offer::query()
            ->with(['shop', 'location'])
            ->where('shop_id', $shop->id)
            ->where(static function ($q) use ($item, $matchedBy): void {
                $q->where('stock_item_id', $item->id);
                if ($matchedBy === 'ean' && $item->ean !== null) {
                    $q->orWhere(static function ($sub) use ($item): void {
                        $sub->where('location_id', $item->location_id)
                            ->whereNull('stock_item_id')
                            ->where('ean', $item->ean);
                    });
                }
            })
            ->orderBy('id')
            ->get()
            ->values()
            ->all();

        return new StockItemByCodeResult(
            matchedBy: $matchedBy,
            stockItem: $item,
            offers: $offers,
        );
    }
}
