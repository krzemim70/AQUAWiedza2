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

    public function minPriceGrosze(): ?int
    {
        if ($this->offers === []) {
            return null;
        }

        $min = $this->offers[0]->priceGrosze;
        foreach ($this->offers as $offer) {
            if ($offer->priceGrosze < $min) {
                $min = $offer->priceGrosze;
            }
        }

        return $min;
    }

    public function maxPriceGrosze(): ?int
    {
        if ($this->offers === []) {
            return null;
        }

        $max = $this->offers[0]->priceGrosze;
        foreach ($this->offers as $offer) {
            if ($offer->priceGrosze > $max) {
                $max = $offer->priceGrosze;
            }
        }

        return $max;
    }

    public function minDistanceKm(): ?float
    {
        $min = null;
        foreach ($this->offers as $offer) {
            if ($offer->distanceKm === null) {
                continue;
            }
            if ($min === null || $offer->distanceKm < $min) {
                $min = $offer->distanceKm;
            }
        }

        return $min;
    }

    public function newestOfferTimestamp(): int
    {
        $max = 0;
        foreach ($this->offers as $offer) {
            $ts = ($offer->createdAt ?? $offer->validFrom)->getTimestamp();
            if ($ts > $max) {
                $max = $ts;
            }
        }

        return $max;
    }

    public function newestOfferId(): int
    {
        $max = 0;
        foreach ($this->offers as $offer) {
            if ($offer->id > $max) {
                $max = $offer->id;
            }
        }

        return $max;
    }
}
