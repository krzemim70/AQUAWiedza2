<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\ShopState;

/** Publiczny profil sklepu prezentowany na stronie `/sklepy/{slug}`. */
final readonly class PublicShopProfile
{
    /**
     * @param  list<PublicShopLocation>  $locations
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $slug,
        public ShopState $state,
        public SellerProfileData $seller,
        public ShopRating $rating,
        public array $locations = [],
    ) {}

    public function isActive(): bool
    {
        return $this->state === ShopState::Active;
    }

    public function isGone(): bool
    {
        return in_array($this->state, [ShopState::Suspended, ShopState::Ended], true);
    }

    /** @return list<string> */
    public function cities(): array
    {
        $cities = [];
        foreach ($this->locations as $location) {
            $city = trim($location->city);
            if ($city !== '' && ! in_array($city, $cities, true)) {
                $cities[] = $city;
            }
        }

        return $cities;
    }

    public function offersDelivery(): bool
    {
        foreach ($this->locations as $location) {
            if ($location->offersDelivery) {
                return true;
            }
        }

        return false;
    }

    public function offersShipping(): bool
    {
        foreach ($this->locations as $location) {
            if ($location->shippingMethods !== []) {
                return true;
            }
        }

        return false;
    }
}
