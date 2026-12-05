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
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\EanNumber;

/**
 * Publiczna wyszukiwarka katalogu i kodów kreskowych.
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

    public function handle(string $rawQuery, bool $includeOffers = true): CatalogSearchResult
    {
        $phrase = trim($rawQuery);
        $minChars = (int) $this->settings->get(SettingKey::SearchMinChars);

        if ($phrase === '') {
            return new CatalogSearchResult(
                query: '',
                isBarcode: false,
                tooShort: false,
                minChars: $minChars,
                hits: [],
            );
        }

        if (EanNumber::isValidBarcode($phrase)) {
            return $this->searchByBarcode($phrase, $minChars, $includeOffers);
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

        $entries = $this->findProduct->handle($phrase);
        $offersByKey = $includeOffers ? $this->loadOffersForEntries($entries) : [];

        $hits = array_map(
            static fn (CatalogEntry $entry): CatalogSearchHit => new CatalogSearchHit(
                entry: $entry,
                offers: $offersByKey[$entry->area->value.':'.$entry->id] ?? [],
            ),
            $entries,
        );

        return new CatalogSearchResult(
            query: $phrase,
            isBarcode: false,
            tooShort: false,
            minChars: $minChars,
            hits: $hits,
        );
    }

    private function searchByBarcode(string $code, int $minChars, bool $includeOffers): CatalogSearchResult
    {
        $eanOffers = $this->publicOffers->forEan($code);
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
            $entry = $this->catalog->find($item['area'], $item['id']);
            if ($entry === null) {
                continue;
            }

            $offers = [];
            if ($includeOffers) {
                $offers = $item['offers'] !== []
                    ? $item['offers']
                    : ($this->publicOffers->forRecords($entry->area, [$entry->id])[$entry->id] ?? []);
            }

            $hits[] = new CatalogSearchHit(
                entry: $entry,
                offers: $offers,
                matchedByOfferEan: $item['fromOffer'],
                matchedBySpecEan: $item['fromSpec'],
            );
        }

        usort(
            $hits,
            static fn (CatalogSearchHit $a, CatalogSearchHit $b): int => [Catalog::fold($a->entry->name), $a->entry->id]
                <=> [Catalog::fold($b->entry->name), $b->entry->id],
        );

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
    private function loadOffersForEntries(array $entries): array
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
            $byRecord = $this->publicOffers->forRecords(Area::from($areaValue), array_values(array_unique($ids)));
            foreach ($byRecord as $legacyId => $offers) {
                $result[$areaValue.':'.$legacyId] = $offers;
            }
        }

        return $result;
    }
}
