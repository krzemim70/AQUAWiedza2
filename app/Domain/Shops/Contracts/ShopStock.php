<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\InStockDecision;
use App\Domain\Shops\Data\StockItemSummary;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockItem;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Kontrakt odczytu kartoteki magazynowej i kwalifikacji „Na stanie” dla innych modułów (bez zapytań do cudzych tabel).
 */
class ShopStock
{
    public function __construct(
        private ResolveAccess $resolveAccess,
        private Access $access,
        private InStockEligibility $inStock,
    ) {}

    public function findForShop(User $actor, int $shopId, int $stockItemId): ?StockItemSummary
    {
        $this->authorizeRead($actor, $shopId);

        $item = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId)
            ->whereKey($stockItemId)
            ->first();

        return $item === null ? null : $this->toSummary($item);
    }

    /**
     * Wyszukuje pozycję kartoteki sklepu po wewnętrznym kodzie EAN `29...` lub fabrycznym kodzie `ean`.
     */
    public function findByBarcode(User $actor, int $shopId, string $code): ?StockItemSummary
    {
        $this->authorizeRead($actor, $shopId);

        $trimmed = trim($code);
        if ($trimmed === '') {
            return null;
        }

        $query = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId);

        $parsedId = EanNumber::parseStockItemId($trimmed);
        if ($parsedId !== null) {
            $item = $query->whereKey($parsedId)->where('internal_ean13', $trimmed)->first();
        } else {
            $item = $query->where('ean', $trimmed)->orderBy('id')->first();
        }

        return $item === null ? null : $this->toSummary($item);
    }

    /**
     * @return list<StockItemSummary>
     */
    public function listForShop(User $actor, int $shopId, ?int $locationId = null, bool $onlyActive = true): array
    {
        $this->authorizeRead($actor, $shopId);

        $query = StockItem::query()
            ->with('offer:id,stock_item_id')
            ->where('shop_id', $shopId);

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        }
        if ($onlyActive) {
            $query->where('active', true);
        }

        $items = $query->orderBy('id')->get();

        return $items->map(fn (StockItem $item): StockItemSummary => $this->toSummary($item))->values()->all();
    }

    public function inStockStatusForOffer(int $offerId): InStockDecision
    {
        $offer = Offer::query()->with(['shop', 'location'])->find($offerId);
        if ($offer === null) {
            return new InStockDecision(false, 'offer_not_found');
        }

        return $this->inStock->evaluate($offer);
    }

    private function authorizeRead(User $actor, int $shopId): void
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeRead, ['shop_id' => $shopId]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do odczytu modułu magazynu.');

        $shop = Shop::findOrFail($shopId);
        if ($actor->is_admin) {
            return;
        }

        $this->access->authorizeBackofficeRead($actor, $shop);
    }

    private function toSummary(StockItem $item): StockItemSummary
    {
        return new StockItemSummary(
            id: $item->id,
            shopId: $item->shop_id,
            locationId: $item->location_id,
            area: $item->area,
            legacyId: $item->legacy_id,
            variant: $item->variant,
            name: $item->name,
            sku: $item->sku,
            ean: $item->ean,
            internalEan13: $item->internal_ean13,
            unit: $item->unit,
            vatRate: $item->vat_rate,
            retailPriceGrosze: $item->retail_price_grosze,
            lastCostNetGrosze: $item->last_cost_net_grosze,
            lastCostGrossGrosze: $item->last_cost_gross_grosze,
            sellableQty: $item->sellable_qty,
            quarantineQty: $item->quarantine_qty,
            reservedQty: $item->reserved_qty,
            minQty: $item->min_qty,
            tracksBatches: $item->tracks_batches,
            version: $item->version,
            active: $item->active,
            offerId: $item->offer?->id,
        );
    }
}
