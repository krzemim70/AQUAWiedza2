<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;

/** Parametry filtrowania i sortowania publicznych ofert (niezależne od warstwy HTTP). */
final readonly class OfferFilter
{
    public function __construct(
        public ?string $city = null,
        public ?Area $area = null,
        public bool $inStockOnly = false,
        public bool $deliveryOnly = false,
        public bool $shippingOnly = false,
        public ?int $minPriceGrosze = null,
        public ?int $maxPriceGrosze = null,
        public OfferSort $sort = OfferSort::Relevance,
        public ?int $shopId = null,
    ) {}

    /** Czy aktywny jest filtr ograniczający po atrybutach oferty (nie tylko po obszarze katalogu). */
    public function hasOfferFilters(): bool
    {
        return $this->city !== null
            || $this->inStockOnly
            || $this->deliveryOnly
            || $this->shippingOnly
            || $this->minPriceGrosze !== null
            || $this->maxPriceGrosze !== null;
    }

    /** Czy ustawiono jakikolwiek filtr listy. */
    public function hasAnyFilter(): bool
    {
        return $this->area !== null || $this->hasOfferFilters();
    }

    /** Sprawdza kryteria ceny, stanu i dowozu dla pojedynczej oferty (bez filtra miasta). */
    public function matchesOfferAttributes(PublicOffer $offer): bool
    {
        if ($this->shopId !== null && $offer->shopId !== $this->shopId) {
            return false;
        }

        if ($this->area !== null && $offer->area !== $this->area) {
            return false;
        }

        if ($this->inStockOnly && ! $offer->inStock) {
            return false;
        }

        if ($this->deliveryOnly && ! $offer->offersDelivery()) {
            return false;
        }

        if ($this->shippingOnly && ! $offer->offersShipping()) {
            return false;
        }

        if ($this->minPriceGrosze !== null && $offer->priceGrosze < $this->minPriceGrosze) {
            return false;
        }

        if ($this->maxPriceGrosze !== null && $offer->priceGrosze > $this->maxPriceGrosze) {
            return false;
        }

        return true;
    }
}
