<?php

namespace App\Http\Controllers;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\StructuredData;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\OfferSort;
use App\Http\ListingFilters;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Publiczne strony /promocje i /promocje/{campaign} (cienka warstwa nad kontraktami Campaigns i PublicOffers). */
class PromotionsController
{
    public function __construct(
        private Campaigns $campaigns,
        private PublicOffers $offers,
        private ResolveAccess $access,
        private ListingFilters $listingFilters,
    ) {}

    public function index(Request $request): View
    {
        $filterState = $this->listingFilters->fromRequest(
            request: $request,
            baseUrl: route('promotions.index'),
            defaultUserCity: true,
        );

        $allCards = $this->offers->promoted(
            city: $filterState->selectedCity,
            campaignId: null,
            area: $filterState->filter->area,
            filter: $filterState->filter,
        );
        $paginator = $this->listingFilters->paginate($allCards, $filterState->page, $request->url());
        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Promocje', 'url' => route('promotions.index')],
        ];

        return view('promotions.index', [
            'campaigns' => $this->campaigns->active(),
            'cards' => $paginator->items(),
            'paginator' => $paginator,
            'cities' => $filterState->cities,
            'selectedCity' => $filterState->selectedCity,
            'selectedCityValue' => $filterState->selectedCityValue,
            'selectedArea' => $filterState->filter->area,
            'areas' => Area::cases(),
            'sorts' => OfferSort::cases(),
            'filterState' => $filterState,
            'canCart' => $this->canUseCart($request),
            'guest' => $request->user() === null,
            'loginUrl' => $this->loginUrl($request),
            'displayTimezone' => (string) config('app.display_timezone'),
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => StructuredData::breadcrumbs($breadcrumbs),
        ]);
    }

    public function show(Request $request, string $campaign): View
    {
        $activeCampaign = $this->campaigns->findActiveBySlug($campaign);
        abort_if($activeCampaign === null, 404);

        $filterState = $this->listingFilters->fromRequest(
            request: $request,
            baseUrl: route('promotions.show', $activeCampaign->slug),
            defaultUserCity: true,
        );

        $allCards = $this->offers->promoted(
            city: $filterState->selectedCity,
            campaignId: $activeCampaign->id,
            area: $filterState->filter->area,
            filter: $filterState->filter,
        );
        $paginator = $this->listingFilters->paginate($allCards, $filterState->page, $request->url());
        $breadcrumbs = [
            ['name' => 'Strona główna', 'url' => route('home')],
            ['name' => 'Promocje', 'url' => route('promotions.index')],
            ['name' => $activeCampaign->name, 'url' => route('promotions.show', $activeCampaign->slug)],
        ];

        return view('promotions.show', [
            'campaign' => $activeCampaign,
            'cards' => $paginator->items(),
            'paginator' => $paginator,
            'cities' => $filterState->cities,
            'selectedCity' => $filterState->selectedCity,
            'selectedCityValue' => $filterState->selectedCityValue,
            'selectedArea' => $filterState->filter->area,
            'areas' => Area::cases(),
            'sorts' => OfferSort::cases(),
            'filterState' => $filterState,
            'canCart' => $this->canUseCart($request),
            'guest' => $request->user() === null,
            'loginUrl' => $this->loginUrl($request),
            'displayTimezone' => (string) config('app.display_timezone'),
            'breadcrumbs' => $breadcrumbs,
            'jsonLd' => StructuredData::breadcrumbs($breadcrumbs),
        ]);
    }

    private function loginUrl(Request $request): string
    {
        return str_replace('%2F', '/', route('login', ['wroc' => $request->getRequestUri()]));
    }

    private function canUseCart(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $this->access->handle($user, Feature::ShopCart)->allowed;
    }
}
