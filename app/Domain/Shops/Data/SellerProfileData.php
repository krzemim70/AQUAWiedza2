<?php

namespace App\Domain\Shops\Data;

final readonly class SellerProfileData
{
    public function __construct(
        public int $shopId,
        public string $name,
        public string $nip,
        public ?string $address,
        public ?string $contactEmail,
        public ?string $contactPhone,
        public bool $isBusiness = true,
        public bool $prohibitedSpeciesDeclared = false,
        public ?string $shopTermsVersion = null,
        public string $slug = '',
        public ?string $returnPolicy = null,
    ) {}
}
