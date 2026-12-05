<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Domain\Shops\Actions\FindStockItemByCode;
use App\Domain\Shops\EffectivePrice;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Offer;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopStockController
{
    public function __construct(
        private FindStockItemByCode $findByCode,
        private InStockEligibility $eligibility,
    ) {}

    public function byCode(Request $request, string $code): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'location_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $locationId = isset($validated['location_id']) ? (int) $validated['location_id'] : null;
        $result = $this->findByCode->handle($actor, $shop, $code, $locationId);

        if ($result === null) {
            throw new ShopApiException(404, 'resource_not_found', 'Nie znaleziono pozycji kartoteki o podanym kodzie.');
        }

        $item = $result->stockItem;
        $inStockMap = $this->eligibility->forOffers($result->offers);
        $now = now();

        $offers = array_map(static fn (Offer $offer): array => [
            'offer_id' => $offer->id,
            'location_id' => $offer->location_id,
            'stock_item_id' => $offer->stock_item_id,
            'external_sku' => $offer->external_sku,
            'ean' => $offer->ean,
            'area' => $offer->area->value,
            'legacy_id' => $offer->legacy_id,
            'variant' => $offer->variant,
            'state' => $offer->state->value,
            'price_grosze' => $offer->price_grosze,
            'promo_price_grosze' => EffectivePrice::promoActive($offer, $now) ? $offer->promo_price_grosze : null,
            'effective_price_grosze' => EffectivePrice::of($offer, $now),
            'free_qty' => $offer->free_qty,
            'reserved_qty' => $offer->reserved_qty,
            'stock_source' => $offer->stock_source->value,
            'stock_synced_at' => $offer->stock_synced_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'in_stock' => $inStockMap[$offer->id] ?? false,
            'version' => $offer->version,
            'valid_from' => $offer->valid_from->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'valid_to' => $offer->valid_to->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ], $result->offers);

        return new JsonResponse([
            'data' => [
                'matched_by' => $result->matchedBy,
                'stock_item' => [
                    'id' => $item->id,
                    'location_id' => $item->location_id,
                    'area' => $item->area?->value,
                    'legacy_id' => $item->legacy_id,
                    'is_private' => $item->isPrivate(),
                    'name' => $item->name,
                    'variant' => $item->variant,
                    'sku' => $item->sku,
                    'ean' => $item->ean,
                    'internal_ean13' => $item->internal_ean13,
                    'unit' => $item->unit->value,
                    'vat_rate' => $item->vat_rate->value,
                    'retail_price_grosze' => $item->retail_price_grosze,
                    'min_qty' => $item->min_qty,
                    'active' => $item->active,
                    'version' => $item->version,
                ],
                'stock' => [
                    'sellable_qty' => $item->sellable_qty,
                    'reserved_qty' => $item->reserved_qty,
                    'quarantine_qty' => $item->quarantine_qty,
                    'total_qty' => $item->totalQty(),
                ],
                'offers' => $offers,
            ],
        ]);
    }
}
