<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Data\PublicShopLocation;
use App\Domain\Shops\Data\PublicShopProfile;
use App\Domain\Shops\Data\PublicShopShippingMethod;
use App\Domain\Shops\Data\SellerProfileData;
use App\Domain\Shops\Data\ShopRating;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\ShopSlug;
use Illuminate\Support\Carbon;

class PublicShops
{
    public function __construct(private ?ShopRatings $ratings = null) {}

    /** @return array<int, string> id => nazwa aktywnego sklepu */
    public function activeNames(): array
    {
        return Shop::query()->where('state', ShopState::Active->value)->orderBy('name')->pluck('name', 'id')->all();
    }

    public function isActive(int $shopId): bool
    {
        return Shop::query()->whereKey($shopId)->where('state', ShopState::Active->value)->exists();
    }

    /**
     * Wyszukuje sklep po slugu (niezależnie od stanu) do rozstrzygnięcia 200 / 404 / 410.
     */
    public function findBySlug(string $slug): ?PublicShopProfile
    {
        $normalized = ShopSlug::normalize($slug);
        if ($normalized === '') {
            return null;
        }

        $shop = Shop::query()
            ->where('slug', $normalized)
            ->with(['locations' => fn ($q) => $q->where('active', true)->orderBy('id')->with('activeShippingMethods')])
            ->first();

        return $shop === null ? null : $this->toProfile($shop);
    }

    /**
     * Wyszukuje wyłącznie aktywny sklep po slugu.
     */
    public function findActiveBySlug(string $slug): ?PublicShopProfile
    {
        $profile = $this->findBySlug($slug);

        return $profile !== null && $profile->isActive() ? $profile : null;
    }

    /**
     * Rozpoznaje sklep po liczbowym ID (do przekierowań 301 i obsługi 404/410 dla starych adresów `/sklepy/{id}`).
     *
     * @return array{id: int, slug: string, state: ShopState}|null
     */
    public function resolveById(int $shopId): ?array
    {
        $shop = Shop::query()->find($shopId, ['id', 'slug', 'state']);
        if ($shop === null) {
            return null;
        }

        return [
            'id' => $shop->id,
            'slug' => $shop->slug,
            'state' => $shop->state,
        ];
    }

    /**
     * Lista aktywnych sklepów do mapy witryny (`/sitemap-shops.xml`).
     *
     * @return list<array{slug: string, updatedAt: Carbon|null, reviewsUpdatedAt: Carbon|null}>
     */
    public function activeForSitemap(): array
    {
        /** @var list<array{slug: string, updatedAt: Carbon|null, reviewsUpdatedAt: Carbon|null}> $rows */
        $rows = [];
        $shops = Shop::query()
            ->where('state', ShopState::Active->value)
            ->orderBy('id')
            ->get(['id', 'slug', 'updated_at']);

        if ($shops->isEmpty()) {
            return [];
        }

        /** @var array<int, string|null> $reviewUpdatedByShop */
        $reviewUpdatedByShop = Review::published()
            ->whereIn('shop_id', $shops->pluck('id')->all())
            ->groupBy('shop_id')
            ->selectRaw('shop_id, MAX(updated_at) as last_updated')
            ->pluck('last_updated', 'shop_id')
            ->all();

        foreach ($shops as $shop) {
            $rawReviewDate = $reviewUpdatedByShop[$shop->id] ?? null;
            $reviewsUpdatedAt = is_string($rawReviewDate) && $rawReviewDate !== ''
                ? Carbon::parse($rawReviewDate)
                : $shop->updated_at;

            $rows[] = [
                'slug' => $shop->slug,
                'updatedAt' => $shop->updated_at,
                'reviewsUpdatedAt' => $reviewsUpdatedAt,
            ];
        }

        return $rows;
    }

    /**
     * Lekki podpis i ostatnia data aktualizacji aktywnych sklepów i opinii do cache i lastmod mapy witryny.
     *
     * @return array{count: int, lastmod: Carbon|null, signature: string}
     */
    public function sitemapMeta(): array
    {
        $shopStats = Shop::query()
            ->where('state', ShopState::Active->value)
            ->selectRaw('COUNT(*) as cnt, MAX(updated_at) as last_updated')
            ->toBase()
            ->first();

        if (! is_object($shopStats)) {
            return ['count' => 0, 'lastmod' => null, 'signature' => '0:'];
        }

        $count = is_numeric($shopStats->cnt ?? null) ? (int) $shopStats->cnt : 0;
        if ($count === 0) {
            return ['count' => 0, 'lastmod' => null, 'signature' => '0:'];
        }

        $rawShopMod = $shopStats->last_updated ?? null;
        $shopMod = is_string($rawShopMod) && $rawShopMod !== '' ? Carbon::parse($rawShopMod) : null;

        $reviewStats = Review::published()
            ->whereIn('shop_id', Shop::query()->where('state', ShopState::Active->value)->select('id'))
            ->selectRaw('COUNT(*) as cnt, MAX(updated_at) as last_updated')
            ->toBase()
            ->first();

        $reviewCount = 0;
        $reviewMod = null;
        if (is_object($reviewStats)) {
            $reviewCount = is_numeric($reviewStats->cnt ?? null) ? (int) $reviewStats->cnt : 0;
            $rawReviewMod = $reviewStats->last_updated ?? null;
            $reviewMod = is_string($rawReviewMod) && $rawReviewMod !== '' ? Carbon::parse($rawReviewMod) : null;
        }

        $lastmod = $shopMod;
        if ($reviewMod !== null && ($lastmod === null || $reviewMod->gt($lastmod))) {
            $lastmod = $reviewMod;
        }

        return [
            'count' => $count,
            'lastmod' => $lastmod,
            'signature' => $count.':'.($shopMod?->toAtomString() ?? '').':'.$reviewCount.':'.($reviewMod?->toAtomString() ?? ''),
        ];
    }

    /**
     * @param  list<int>  $shopIds
     * @return array<int, SellerProfileData>
     */
    public function sellersByIds(array $shopIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $shopIds)));
        if ($ids === []) {
            return [];
        }

        return Shop::query()
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (Shop $shop): array => [
                $shop->id => $this->toSeller($shop),
            ])
            ->all();
    }

    private function toProfile(Shop $shop): PublicShopProfile
    {
        $rating = $this->ratingsContract()->forShops([$shop->id])[$shop->id] ?? new ShopRating;

        /** @var list<PublicShopLocation> $locations */
        $locations = [];
        foreach ($shop->locations as $location) {
            if (! $location->active) {
                continue;
            }

            /** @var list<PublicShopShippingMethod> $shippingMethods */
            $shippingMethods = [];
            foreach ($location->activeShippingMethods as $method) {
                $shippingMethods[] = new PublicShopShippingMethod(
                    id: $method->id,
                    name: $method->name,
                    feeGrosze: $method->fee_grosze,
                    freeFromGrosze: $method->free_from_grosze,
                );
            }

            $offersDelivery = $location->offersDelivery();
            $address = $location->hide_street_address
                ? null
                : (filled($location->address) ? $location->address : null);

            $locations[] = new PublicShopLocation(
                id: $location->id,
                name: $location->name,
                city: $location->city,
                address: $address,
                phone: filled($location->phone) ? $location->phone : null,
                openingHours: filled($location->opening_hours) ? $location->opening_hours : null,
                offersDelivery: $offersDelivery,
                deliveryRadiusKm: $offersDelivery ? $location->delivery_radius_km : null,
                deliveryFeeGrosze: $offersDelivery ? $location->delivery_fee_grosze : 0,
                deliveryFreeFromGrosze: $offersDelivery ? $location->delivery_free_from_grosze : null,
                shippingMethods: $shippingMethods,
            );
        }

        return new PublicShopProfile(
            id: $shop->id,
            name: $shop->name,
            slug: $shop->slug,
            state: $shop->state,
            seller: $this->toSeller($shop),
            rating: $rating,
            locations: $locations,
        );
    }

    private function toSeller(Shop $shop): SellerProfileData
    {
        return new SellerProfileData(
            shopId: $shop->id,
            name: $shop->name,
            nip: $shop->nip,
            address: $shop->address,
            contactEmail: $shop->contact_email,
            contactPhone: $shop->contact_phone,
            isBusiness: true,
            prohibitedSpeciesDeclared: $shop->prohibited_species_declared_at !== null,
            shopTermsVersion: $shop->shop_terms_version,
            slug: $shop->slug,
            returnPolicy: $shop->return_policy,
        );
    }

    private function ratingsContract(): ShopRatings
    {
        return $this->ratings ??= app(ShopRatings::class);
    }
}
