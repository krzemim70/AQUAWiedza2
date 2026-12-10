<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\Models\FeaturedSource;

/** Karta wyróżnionej oferty („Promowane”) zwracana przez kontrakt FeaturedOffers. */
final readonly class FeaturedOfferCard
{
    public function __construct(
        public int $featuredId,
        public PublicOffer $offer,
        public string $recordName,
        public ?string $thumbnailUrl,
        public FeaturedPlacement $placement,
        public FeaturedSource $source,
        public int $priority,
        public bool $withDelivery,
        public bool $thumbnailIsFallback = false,
    ) {}
}
