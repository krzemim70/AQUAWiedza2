<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Actions\SearchCatalog;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\EanNumber;
use App\Http\ListingFilters;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Publiczna wyszukiwarka katalogu po nazwie, ID rekordu oraz kodzie kreskowym EAN-13 / EAN-8 / UPC-A z filtrami i paginacją. */
class PublicSearchController
{
    public function __invoke(Request $request, SearchCatalog $search, ResolveAccess $access, ListingFilters $listingFilters): View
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
        $hasSearchActivity = $result->query !== ''
            || $filterState->filter->hasAnyFilter()
            || $filterState->filter->sort !== OfferSort::Relevance;

        return view('public.search', [
            'result' => $result,
            'hits' => $paginator->items(),
            'paginator' => $paginator,
            'totalHits' => count($result->hits),
            'hasSearchActivity' => $hasSearchActivity,
            'canOffers' => $canOffers,
            'barcodeFormat' => $result->isBarcode ? EanNumber::barcodeFormat($result->query) : null,
            'filterState' => $filterState,
            'areas' => Area::cases(),
            'sorts' => OfferSort::cases(),
        ]);
    }
}
