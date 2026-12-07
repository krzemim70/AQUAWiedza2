<?php

namespace App\Http;

use App\Domain\Shops\Services\Data\ServiceFilter;

/**
 * Stan formularza filtrów, aktywnych etykiet i parametrów SEO dla `/sklep/uslugi*`.
 */
final readonly class ServiceListingFilterState
{
    /**
     * @param  list<string>  $cities
     * @param  list<int>  $radiusOptions
     * @param  list<array{key: string, label: string, removeUrl: string}>  $activeChips
     * @param  array<string, string>  $filterHiddenParams
     */
    public function __construct(
        public ServiceFilter $filter,
        public ?string $selectedCity,
        public string $selectedCityValue,
        public array $cities,
        public array $radiusOptions,
        public string $minPriceInput,
        public string $maxPriceInput,
        public array $activeChips,
        public string $clearUrl,
        public bool $hasExplicitFiltersOrSort,
        public int $page,
        public string $canonicalUrl,
        public string $baseUrl,
        public string $allCitiesValue = '',
        public array $filterHiddenParams = [],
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
