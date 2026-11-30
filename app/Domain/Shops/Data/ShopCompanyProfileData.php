<?php

namespace App\Domain\Shops\Data;

final readonly class ShopCompanyProfileData
{
    public function __construct(
        public string $address,
        public string $contactEmail,
        public string $contactPhone,
        public bool $declareProhibitedSpecies = false,
        public bool $acceptShopTerms = false,
    ) {}
}
