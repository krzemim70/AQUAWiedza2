<?php

namespace App\Domain\Shops\Services\Data;

use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Services\Models\ServiceMode;

/** Parametry filtrowania i sortowania publicznych ofert usług (niezależne od warstwy HTTP). */
final readonly class ServiceFilter
{
    public function __construct(
        public ?string $city = null,
        public ?int $radiusKm = null,
        public ?ServiceMode $mode = null,
        public ?int $minPriceGrosze = null,
        public ?int $maxPriceGrosze = null,
        public OfferSort $sort = OfferSort::Relevance,
    ) {}

    public function hasAnyFilter(): bool
    {
        return $this->city !== null
            || $this->radiusKm !== null
            || $this->mode !== null
            || $this->minPriceGrosze !== null
            || $this->maxPriceGrosze !== null;
    }
}
