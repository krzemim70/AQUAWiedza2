<?php

namespace App\Domain\Advisor\Actions;

use App\Domain\Advisor\Data\CatalogSearchHit;
use App\Domain\Advisor\Data\CatalogSearchResult;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\EanNumber;

/**
 * Publiczna wyszukiwarka katalogu i kodów kreskowych z filtrami i sortowaniem.
 * Rozpoznaje poprawny kod EAN-13 / EAN-8 / UPC-A (z cyfrą kontrolną) i szuka wyłącznie w aktywnych,
 * publicznych ofertach oraz zweryfikowanych specyfikacjach `catalog_record_specs` (nigdy w prywatnej kartotece sklepu).
 */
class SearchCatalog
{
    public function __construct(
        private Catalog $catalog,
        private PublicOffers $publicOffers,
        private StructuredSpecs $structuredSpecs,
        private FindProduct $findProduct,
        private Settings $settings,
    ) {}

    public function handle(string $rawQuery, bool $includeOffers = true, ?OfferFilter $filter = null, ?int $candidateLimit = null): CatalogSearchResult
    {
        $phrase = trim($rawQuery);
        $minChars = (int) $this->settings->get(SettingKey::SearchMinChars);
        $effectiveFilter = $filter ?? new OfferFilter;
        $browseWithoutQuery = $filter !== null && ($filter->hasAnyFilter() || $filter->sort !== OfferSort::Relevance);

        if ($phrase === '') {
            if (! $browseWithoutQuery) {
                return new CatalogSearchResult(
                    query: '',
                    isBarcode: false,
                    tooShort: false,
                    minChars: $minChars,
                    hits: [],
                );
            }

            return $this->browseFiltered($minChars, $includeOffers, $effectiveFilter);
        }

        if (EanNumber::isValidBarcode($phrase)) {
            return $this->searchByBarcode($phrase, $minChars, $includeOffers, $effectiveFilter);
        }

        if (mb_strlen(Catalog::fold($phrase)) < $minChars) {
            return new CatalogSearchResult(
                query: $phrase,
                isBarcode: false,
                tooShort: true,
                minChars: $minChars,
                hits: [],
            );
        }

        $areas = $effectiveFilter->area !== null ? [$effectiveFilter->area] : Area::cases();
        // Limit kandydatów w zapytaniu SQL (np. API mobilne); przy filtrach ofertowych nie ucinamy przed filtrem.
        $cap = $candidateLimit !== null && ! $effectiveFilter->hasOfferFilters();
        $entries = $this->findProduct->handle($phrase, areas: $areas, applyLimit: $cap, limit: $cap ? $candidateLimit : null);
        $offersByKey = $includeOffers ? $this->loadOffersForEntries($entries, $effectiveFilter) : [];

        $hits = [];
        foreach ($entries as $entry) {
            $offers = $offersByKey[$entry->area->value.':'.$entry->id] ?? [];
            if ($effectiveFilter->hasOfferFilters() && $offers === []) {
                continue;
            }
            $hits[] = new CatalogSearchHit(
                entry: $entry,
                offers: $offers,
            );
        }

        $hits = $this->sortHits($hits, $effectiveFilter->sort, $phrase);

        return new CatalogSearchResult(
            query: $phrase,
            isBarcode: false,
            tooShort: false,
            minChars: $minChars,
            hits: $hits,
        );
    }

    private function browseFiltered(int $minChars, bool $includeOffers, OfferFilter $filter): CatalogSearchResult
    {
        if ($filter->hasOfferFilters()) {
            if (! $includeOffers) {
                return new CatalogSearchResult(
                    query: '',
                    isBarcode: false,
                    tooShort: false,
                    minChars: $minChars,
                    hits: [],
                );
            }

            $offers = $this->publicOffers->search($filter);
            if ($offers === []) {
                return new CatalogSearchResult(
                    query: '',
                    isBarcode: false,
                    tooShort: false,
                    minChars: $minChars,
                    hits: [],
                );
            }

            /** @var array<string, list<PublicOffer>> $offersByKey */
            $offersByKey = [];
            /** @var array<string, list<string>> $idsByArea */
            $idsByArea = [];
            foreach ($offers as $offer) {
                $key = $offer->area->value.':'.$offer->legacyId;
                $offersByKey[$key][] = $offer;
                $idsByArea[$offer->area->value][] = $offer->legacyId;
            }

            $hits = [];
            foreach ($idsByArea as $areaValue => $ids) {
                $area = Area::from($areaValue);
                $entries = $this->catalog->snapshot($area, ids: array_values(array_unique($ids)));
                foreach ($entries as $entry) {
                    $entryOffers = $offersByKey[$areaValue.':'.$entry->id] ?? [];
                    if ($entryOffers === []) {
                        continue;
                    }
                    $hits[] = new CatalogSearchHit(
                        entry: $entry,
                        offers: $entryOffers,
                    );
                }
            }

            return new CatalogSearchResult(
                query: '',
                isBarcode: false,
                tooShort: false,
                minChars: $minChars,
                hits: $this->sortHits($hits, $filter->sort, ''),
            );
        }

        $areas = $filter->area !== null ? [$filter->area] : Area::cases();
        $entries = [];
        foreach ($areas as $area) {
            foreach ($this->catalog->snapshot($area) as $entry) {
                $entries[] = $entry;
            }
        }

        $offersByKey = $includeOffers ? $this->loadOffersForEntries($entries, $filter) : [];
        $hits = array_map(
            static fn (CatalogEntry $entry): CatalogSearchHit => new CatalogSearchHit(
                entry: $entry,
                offers: $offersByKey[$entry->area->value.':'.$entry->id] ?? [],
            ),
            $entries,
        );

        return new CatalogSearchResult(
            query: '',
            isBarcode: false,
            tooShort: false,
            minChars: $minChars,
            hits: $this->sortHits($hits, $filter->sort, ''),
        );
    }

    private function searchByBarcode(string $code, int $minChars, bool $includeOffers, OfferFilter $filter): CatalogSearchResult
    {
        $eanOffers = $this->publicOffers->forEan($code, $filter->city, $filter);
        $specs = $this->structuredSpecs->findByEan($code);

        /** @var array<string, array{area: Area, id: string, offers: list<PublicOffer>, fromOffer: bool, fromSpec: bool}> $matched */
        $matched = [];

        foreach ($eanOffers as $offer) {
            $key = $offer->area->value.':'.$offer->legacyId;
            if (! isset($matched[$key])) {
                $matched[$key] = [
                    'area' => $offer->area,
                    'id' => $offer->legacyId,
                    'offers' => [],
                    'fromOffer' => false,
                    'fromSpec' => false,
                ];
            }
            $matched[$key]['offers'][] = $offer;
            $matched[$key]['fromOffer'] = true;
        }

        foreach ($specs as $spec) {
            $key = $spec->area->value.':'.$spec->id;
            if (! isset($matched[$key])) {
                $matched[$key] = [
                    'area' => $spec->area,
                    'id' => $spec->id,
                    'offers' => [],
                    'fromOffer' => false,
                    'fromSpec' => false,
                ];
            }
            $matched[$key]['fromSpec'] = true;
        }

        $hits = [];
        foreach ($matched as $item) {
            if ($filter->area !== null && $item['area'] !== $filter->area) {
                continue;
            }

            $entry = $this->catalog->find($item['area'], $item['id']);
            if ($entry === null) {
                continue;
            }

            $offers = [];
            if ($includeOffers) {
                if ($item['offers'] !== []) {
                    $offers = $this->publicOffers->filterOffers($item['offers'], $filter);
                } else {
                    $offers = $this->publicOffers->forRecords($entry->area, [$entry->id], $filter->city, $filter)[$entry->id] ?? [];
                }
            }

            if ($filter->hasOfferFilters() && $offers === []) {
                continue;
            }

            $hits[] = new CatalogSearchHit(
                entry: $entry,
                offers: $offers,
                matchedByOfferEan: $item['fromOffer'],
                matchedBySpecEan: $item['fromSpec'],
            );
        }

        $hits = $this->sortHits($hits, $filter->sort, '');

        return new CatalogSearchResult(
            query: $code,
            isBarcode: true,
            tooShort: false,
            minChars: $minChars,
            hits: $hits,
        );
    }

    /**
     * @param  list<CatalogEntry>  $entries
     * @return array<string, list<PublicOffer>>
     */
    private function loadOffersForEntries(array $entries, OfferFilter $filter): array
    {
        if ($entries === []) {
            return [];
        }

        /** @var array<string, list<string>> $idsByArea */
        $idsByArea = [];
        foreach ($entries as $entry) {
            $idsByArea[$entry->area->value][] = $entry->id;
        }

        $result = [];
        foreach ($idsByArea as $areaValue => $ids) {
            $byRecord = $this->publicOffers->forRecords(Area::from($areaValue), array_values(array_unique($ids)), $filter->city, $filter);
            foreach ($byRecord as $legacyId => $offers) {
                $result[$areaValue.':'.$legacyId] = $offers;
            }
        }

        return $result;
    }

    /**
     * @param  list<CatalogSearchHit>  $hits
     * @return list<CatalogSearchHit>
     */
    private function sortHits(array $hits, OfferSort $sort, string $phrase): array
    {
        $foldedPhrase = Catalog::fold($phrase);

        usort($hits, static function (CatalogSearchHit $a, CatalogSearchHit $b) use ($sort, $foldedPhrase): int {
            $nameA = Catalog::fold($a->entry->name);
            $nameB = Catalog::fold($b->entry->name);

            return match ($sort) {
                OfferSort::Relevance => [
                    $foldedPhrase !== '' ? Catalog::fold($a->entry->id) !== $foldedPhrase : false,
                    $nameA,
                    $a->entry->id,
                ] <=> [
                    $foldedPhrase !== '' ? Catalog::fold($b->entry->id) !== $foldedPhrase : false,
                    $nameB,
                    $b->entry->id,
                ],
                OfferSort::Nearest => [
                    $a->minDistanceKm() === null,
                    $a->minDistanceKm() ?? 999999.0,
                    $nameA,
                    $a->entry->id,
                ] <=> [
                    $b->minDistanceKm() === null,
                    $b->minDistanceKm() ?? 999999.0,
                    $nameB,
                    $b->entry->id,
                ],
                OfferSort::PriceAsc => [
                    $a->minPriceGrosze() === null,
                    $a->minPriceGrosze() ?? PHP_INT_MAX,
                    $nameA,
                    $a->entry->id,
                ] <=> [
                    $b->minPriceGrosze() === null,
                    $b->minPriceGrosze() ?? PHP_INT_MAX,
                    $nameB,
                    $b->entry->id,
                ],
                OfferSort::PriceDesc => [
                    $a->maxPriceGrosze() === null,
                    -($a->maxPriceGrosze() ?? 0),
                    $nameA,
                    $a->entry->id,
                ] <=> [
                    $b->maxPriceGrosze() === null,
                    -($b->maxPriceGrosze() ?? 0),
                    $nameB,
                    $b->entry->id,
                ],
                OfferSort::Newest => [
                    $a->offers === [],
                    -$a->newestOfferTimestamp(),
                    -$a->newestOfferId(),
                    $nameA,
                    $a->entry->id,
                ] <=> [
                    $b->offers === [],
                    -$b->newestOfferTimestamp(),
                    -$b->newestOfferId(),
                    $nameB,
                    $b->entry->id,
                ],
            };
        });

        return $hits;
    }
}
