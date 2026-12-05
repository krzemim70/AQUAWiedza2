<?php

namespace App\Domain\Advisor\Data;

use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\Shops\Data\PublicOffer;

/** Pojedynczy wynik publicznej wyszukiwarki katalogu i kodów kreskowych. */
final readonly class CatalogSearchHit
{
    /**
     * @param  list<PublicOffer>  $offers
     */
    public function __construct(
        public CatalogEntry $entry,
        public array $offers = [],
        public bool $matchedByOfferEan = false,
        public bool $matchedBySpecEan = false,
    ) {}
}
