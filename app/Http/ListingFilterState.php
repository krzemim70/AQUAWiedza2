<?php

namespace App\Http;

use App\Domain\Shops\Data\OfferFilter;

/**
 * Stan formularza filtrów, aktywnych etykiet i parametrów SEO dla /szukaj i /promocje.
 */
final readonly class ListingFilterState
{
    /**
     * @param  list<string>  $cities
     * @param  list<array{key: string, label: string, removeUrl: string}>  $activeChips
     * @param  array<string, string>  $filterHiddenParams
     * @param  array<string, string>  $queryHiddenParams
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
    ) {}

    public function activeFilterCount(): int
    {
        return count($this->activeChips);
    }

    public function hasActiveFilters(): bool
    {
        return $this->activeChips !== [];
    }
}
