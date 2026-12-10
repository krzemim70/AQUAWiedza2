<?php

namespace App\Domain\Shops\Data;

/** Karta pojedynczej oferty na liście sklepu `/sklep*`. */
final readonly class ShopOfferCard
{
    public function __construct(
        public PublicOffer $offer,
        public string $recordName,
        public ?string $thumbnailUrl = null,
        public bool $thumbnailIsTest = false,
        public ?string $thumbnailShopName = null,
        public bool $thumbnailIsFallback = false,
    ) {}
}
