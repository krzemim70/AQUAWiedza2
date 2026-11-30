<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Data\SellerProfileData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;

class PublicShops
{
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
                $shop->id => new SellerProfileData(
                    shopId: $shop->id,
                    name: $shop->name,
                    nip: $shop->nip,
                    address: $shop->address,
                    contactEmail: $shop->contact_email,
                    contactPhone: $shop->contact_phone,
                    isBusiness: true,
                    prohibitedSpeciesDeclared: $shop->prohibited_species_declared_at !== null,
                    shopTermsVersion: $shop->shop_terms_version,
                ),
            ])
            ->all();
    }
}
