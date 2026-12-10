<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Actions\SearchCatalog;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\StructuredData;
use App\Domain\Shops\Contracts\CityShopAlerts;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\EanNumber;
use App\Http\ListingFilters;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Publiczna wyszukiwarka katalogu po nazwie, ID rekordu oraz kodzie kreskowym EAN-13 / EAN-8 / UPC-A z filtrami i paginacją. */
class PublicSearchController
{
    public function __invoke(Request $request, SearchCatalog $search, ResolveAccess $access, ListingFilters $listingFilters, Catalog $catalog, CityShopAlerts $cityShopAlerts): View
    {
        $raw = $request->query('q');
        $query = is_string($raw) ? trim($raw) : '';
        $filterState = $listingFilters->fromRequest(
            request: $request,
            baseUrl: route('catalog.search'),
            defaultUserCity: false,
            queryPhrase: $query,
        );

        $canOffers = $access->handle($request->user(), Feature::PublicOffers)->allowed;
        $result = $search->handle($query, includeOffers: $canOffers, filter: $filterState->filter);
        $paginator = $listingFilters->paginate($result->hits, $filterState->page, $request->url());
        $hits = $paginator->items();
        $hasSearchActivity = $result->query !== ''
            || $filterState->filter->hasAnyFilter()
            || $filterState->filter->sort !== OfferSort::Relevance;

        $shippingFallback = false;
        $fallbackHits = [];
        if ($canOffers && ! $result->tooShort && $hits === [] && $filterState->filter->hasLocation()) {
            $fallbackResult = $search->handle($query, includeOffers: true, filter: $filterState->filter->forShippingFallback());
            if ($fallbackResult->hits !== []) {
                $shippingFallback = true;
                $fallbackHits = array_slice($fallbackResult->hits, 0, $listingFilters->perPage());
            }
        }

        $user = $request->user();
        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $cityAlertCity = $filterState->unknownCity ?? $filterState->selectedCity ?? $userCity;
        $cityAlertRequested = $user !== null && $cityAlertCity !== null
            && $cityShopAlerts->hasForUser($user->id, $cityAlertCity);
        $showCityAlert = $hasSearchActivity && ! $result->tooShort && $hits === [] && $filterState->filter->hasLocation();

        /** @var array<string, string> $thumbnails */
        $thumbnails = [];
        $hitsForThumbs = $hits !== [] ? $hits : $fallbackHits;
        if ($canOffers && $hitsForThumbs !== []) {
            /** @var array<string, list<string>> $idsByArea */
            $idsByArea = [];
            foreach ($hitsForThumbs as $hit) {
                if ($hit->offers !== []) {
                    $idsByArea[$hit->entry->area->value][] = $hit->entry->id;
                }
            }
            foreach ($idsByArea as $areaValue => $ids) {
                $areaEnum = Area::from($areaValue);
                foreach ($catalog->thumbnails($areaEnum, array_values(array_unique($ids))) as $legacyId => $url) {
                    $thumbnails[$areaValue.':'.$legacyId] = $url;
                }
            }
        }

        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Szukaj', 'url' => route('catalog.search')],
        ];

        return view('public.search', [
            'result' => $result,
            'hits' => $hits,
            'shippingFallback' => $shippingFallback,
            'fallbackHits' => $fallbackHits,
            'showCityAlert' => $showCityAlert,
            'cityAlertCity' => $cityAlertCity,
            'cityAlertRequested' => $cityAlertRequested,
            'thumbnails' => $thumbnails,
            'paginator' => $paginator,
            'totalHits' => count($result->hits),
            'hasSearchActivity' => $hasSearchActivity,
            'canOffers' => $canOffers,
            'barcodeFormat' => $result->isBarcode ? EanNumber::barcodeFormat($result->query) : null,
            'filterState' => $filterState,
            'areas' => Area::cases(),
            'sorts' => $filterState->sorts(),
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => StructuredData::breadcrumbs($breadcrumbs),
        ]);
    }
}
