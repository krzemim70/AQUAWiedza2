<?php

namespace App\Domain\Shops\Data;

final readonly class ShopPhotoAccess
{
    public function __construct(
        public bool $allowed,
        public ?string $shopName = null,
        public ?string $acceptedTermsVersion = null,
        public ?string $reason = null,
    ) {}
}
