<?php

namespace App\Http\Controllers;

use App\Domain\Advisor\Actions\SearchCatalog;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\EanNumber;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Publiczna wyszukiwarka katalogu po nazwie, ID rekordu oraz kodzie kreskowym EAN-13 / EAN-8 / UPC-A. */
class PublicSearchController
{
    public function __invoke(Request $request, SearchCatalog $search, ResolveAccess $access): View
    {
        $raw = $request->query('q');
        $query = is_string($raw) ? $raw : '';
        $canOffers = $access->handle($request->user(), Feature::PublicOffers)->allowed;
        $result = $search->handle($query, includeOffers: $canOffers);

        return view('public.search', [
            'result' => $result,
            'canOffers' => $canOffers,
            'barcodeFormat' => $result->isBarcode ? EanNumber::barcodeFormat($result->query) : null,
        ]);
    }
}
