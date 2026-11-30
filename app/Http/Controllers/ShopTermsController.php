<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Models\ShopTermsVersion;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ShopTermsController
{
    public function __invoke(Request $request): View
    {
        $requestedVersion = $request->query('wersja');
        $isPreviewingVersion = is_string($requestedVersion) && $requestedVersion !== '';

        $current = ShopTermsVersion::currentAt();
        $upcoming = ShopTermsVersion::upcomingAt();

        if ($isPreviewingVersion) {
            $selected = ShopTermsVersion::query()->where('version', $requestedVersion)->firstOrFail();
        } else {
            $selected = $current;
        }

        return view('public.shop-terms', [
            'current' => $current,
            'upcoming' => $upcoming,
            'selected' => $selected,
            'isPreviewingVersion' => $isPreviewingVersion,
        ]);
    }
}
