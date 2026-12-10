<?php

namespace App\Http;

use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;

/**
 * Stan formularza filtrów, aktywnych etykiet i parametrów SEO dla /szukaj, /sklep i /promocje.
 */
final readonly class ListingFilterState
{
    /**
     * @param  list<string>  $cities
     * @param  list<array{key: string, label: string, removeUrl: string}>  $activeChips
     * @param  array<string, string>  $filterHiddenParams
     * @param  array<string, string>  $queryHiddenParams
     * @param  list<int>  $radiusOptions
     * @param  list<OfferSort>  $availableSorts
     */
    public function __construct(
        public OfferFilter $filter,
        public ?string $selectedCity,
        public string $selectedCityValue,
        public array $cities,
        public string $minPriceInput,
        public string $maxPriceInput,
        public array $activeChips,
        public string $clearUrl,
        public bool $hasExplicitFiltersOrSort,
        public int $page,
        public string $canonicalUrl,
        public string $baseUrl,
        public string $query = '',
        public array $filterHiddenParams = [],
        public array $queryHiddenParams = [],
        public ?UserLocation $location = null,
        public array $radiusOptions = [10, 25, 50],
        public ?int $selectedRadius = null,
        public ?string $unknownCityMessage = null,
        public ?string $unknownCity = null,
        public bool $canSaveAsUserCity = false,
        public array $availableSorts = [],
    ) {}

    public function activeFilterCount(): int
    {
        return count($this->activeChips);
    }

    public function hasActiveFilters(): bool
    {
        return $this->activeChips !== [];
    }

    /** @return list<OfferSort> */
    public function sorts(): array
    {
        return $this->availableSorts !== [] ? $this->availableSorts : OfferSort::available($this->filter->hasCoordinates());
    }
}
