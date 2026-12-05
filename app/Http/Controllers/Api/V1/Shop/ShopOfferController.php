<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Domain\Shops\Actions\UpdateOfferExternalSku;
use App\Domain\Shops\EffectivePrice;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShopOfferController
{
    public function __construct(
        private InStockEligibility $eligibility,
        private UpdateOfferExternalSku $updateSku,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'state' => ['nullable', 'string', Rule::in(array_map(static fn (OfferState $s): string => $s->value, OfferState::cases()))],
            'external_sku' => ['nullable', 'string', 'max:64'],
            'ean' => ['nullable', 'string', 'max:13'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 50);
        $cursor = isset($validated['cursor']) ? (int) $validated['cursor'] : null;

        $query = Offer::query()
            ->with(['shop', 'location'])
            ->where('shop_id', $shop->id)
            ->orderBy('id');

        if ($cursor !== null) {
            $query->where('id', '>', $cursor);
        }
        if (isset($validated['location_id'])) {
            $query->where('location_id', (int) $validated['location_id']);
        }
        if (isset($validated['state'])) {
            $query->where('state', (string) $validated['state']);
        }
        if (isset($validated['external_sku'])) {
            $query->where('external_sku', trim((string) $validated['external_sku']));
        }
        if (isset($validated['ean'])) {
            $query->where('ean', trim((string) $validated['ean']));
        }

        $fetched = $query->limit($perPage + 1)->get();
        $hasMore = $fetched->count() > $perPage;
        $offers = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched->values();

        $inStockMap = $this->eligibility->forOffers($offers);
        $now = now();

        $data = $offers->map(static fn (Offer $offer): array => [
            'offer_id' => $offer->id,
            'location_id' => $offer->location_id,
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
        ])->all();

        $lastOffer = $offers->last();

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'per_page' => $perPage,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $lastOffer instanceof Offer ? $lastOffer->id : null,
            ],
        ]);
    }

    public function updateMapping(Request $request, int $offerId): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);

        $offer = Offer::where('shop_id', $shop->id)->find($offerId);
        if ($offer === null) {
            throw new ShopApiException(404, 'resource_not_found', 'Nie znaleziono wskazanej oferty.');
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'external_sku' => ['nullable', 'string', 'max:64'],
            'ean' => ['nullable', 'string', 'max:32'],
        ]);

        $hasSku = $request->exists('external_sku');
        $hasEan = $request->exists('ean');

        if (! $hasSku && ! $hasEan) {
            throw ValidationException::withMessages([
                'external_sku' => 'Podaj pole external_sku lub ean.',
            ]);
        }

        $updated = $this->updateSku->handle(
            actor: $actor,
            offer: $offer,
            externalSku: $hasSku && is_string($validated['external_sku'] ?? null) ? $validated['external_sku'] : null,
            updateExternalSku: $hasSku,
            ean: $hasEan && is_string($validated['ean'] ?? null) ? $validated['ean'] : null,
            updateEan: $hasEan,
        );

        return new JsonResponse([
            'data' => [
                'offer_id' => $updated->id,
                'location_id' => $updated->location_id,
                'external_sku' => $updated->external_sku,
                'ean' => $updated->ean,
                'version' => $updated->version,
            ],
        ]);
    }
}
