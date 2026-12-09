<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;

/** Rezultat wyszukania oferty sklepu na potrzeby publicznej karty `/oferta/{id}-{slug}`. */
final readonly class OfferLookupResult
{
    public function __construct(
        public OfferLookupStatus $status,
        public ?PublicOffer $offer = null,
        public ?Area $area = null,
        public ?string $legacyId = null,
        public ?string $recordName = null,
        public ?string $slug = null,
        public ?PublicShopLocation $location = null,
    ) {}
}
