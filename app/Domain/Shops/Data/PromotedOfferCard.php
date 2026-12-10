<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;

/** Karta oferty promocyjnej na publiczne strony /promocje i /promocje/{slug}. */
final readonly class PromotedOfferCard
{
    public function __construct(
        public PublicOffer $offer,
        public string $recordName,
        public Area $area,
        public ?string $thumbnailUrl = null,
        public bool $thumbnailIsFallback = false,
    ) {}
}
