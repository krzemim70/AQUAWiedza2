<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\ShopProfile;

final readonly class ShopCompanyProfileData
{
    public function __construct(
        public string $address,
        public string $contactEmail,
        public string $contactPhone,
        public bool $declareProhibitedSpecies = false,
        public bool $acceptShopTerms = false,
        public ?ShopProfile $profileType = null,
        public ?string $slug = null,
        public ?string $returnPolicy = null,
        public bool $updateReturnPolicy = false,
    ) {}
}
