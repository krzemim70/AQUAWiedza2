<?php

namespace App\Http\Controllers;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\OfferAvailability;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Publiczne strony /promocje i /promocje/{campaign} (cienka warstwa nad kontraktami Campaigns i PublicOffers). */
class PromotionsController
{
    public function __construct(
        private Campaigns $campaigns,
        private PublicOffers $offers,
        private ResolveAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $filters = $this->resolveFilters($request);

        return view('promotions.index', [
            'campaigns' => $this->campaigns->active(),
            'cards' => $this->offers->promoted($filters['filterCity'], null, $filters['selectedArea']),
            'cities' => $filters['cities'],
            'selectedCity' => $filters['selectedCity'],
            'selectedCityValue' => $filters['selectedCityValue'],
            'selectedArea' => $filters['selectedArea'],
            'areas' => Area::cases(),
            'canCart' => $this->canUseCart($request),
            'displayTimezone' => (string) config('app.display_timezone'),
        ]);
    }

    public function show(Request $request, string $campaign): View
    {
        $activeCampaign = $this->campaigns->findActiveBySlug($campaign);
        abort_if($activeCampaign === null, 404);

        $filters = $this->resolveFilters($request);

        return view('promotions.show', [
            'campaign' => $activeCampaign,
            'cards' => $this->offers->promoted($filters['filterCity'], $activeCampaign->id, $filters['selectedArea']),
            'cities' => $filters['cities'],
            'selectedCity' => $filters['selectedCity'],
            'selectedCityValue' => $filters['selectedCityValue'],
            'selectedArea' => $filters['selectedArea'],
            'areas' => Area::cases(),
            'canCart' => $this->canUseCart($request),
            'displayTimezone' => (string) config('app.display_timezone'),
        ]);
    }

    /**
     * @return array{
     *     filterCity: ?string,
     *     selectedCity: ?string,
     *     selectedCityValue: string,
     *     selectedArea: ?Area,
     *     cities: list<string>,
     * }
     */
    private function resolveFilters(Request $request): array
    {
        $cities = $this->offers->activeCities();
        $filterCity = null;

        if ($request->query->has('miasto')) {
            $rawCity = $request->query('miasto');
            $trimmed = is_string($rawCity) ? trim($rawCity) : '';
            if ($trimmed !== '' && mb_strtolower($trimmed) !== 'wszystkie') {
                $filterCity = $trimmed;
            }
        } else {
            $userCity = trim((string) ($request->user()?->city ?? ''));
            if ($userCity !== '') {
                $filterCity = $userCity;
            }
        }

        $selectedCity = null;
        if ($filterCity !== null) {
            $wantedKey = OfferAvailability::cityKey($filterCity);
            $matched = null;
            foreach ($cities as $city) {
                if (OfferAvailability::cityKey($city) === $wantedKey) {
                    $matched = $city;
                    break;
                }
            }
            $selectedCity = $matched ?? $filterCity;
            if ($matched === null) {
                $cities[] = $selectedCity;
                sort($cities, SORT_STRING);
            }
        }

        $rawArea = $request->query('obszar');
        $selectedArea = is_string($rawArea) ? Area::tryFrom($rawArea) : null;

        return [
            'filterCity' => $filterCity,
            'selectedCity' => $selectedCity,
            'selectedCityValue' => $selectedCity ?? 'wszystkie',
            'selectedArea' => $selectedArea,
            'cities' => $cities,
        ];
    }

    private function canUseCart(Request $request): bool
    {
        $user = $request->user();

        return $user !== null && $this->access->handle($user, Feature::ShopCart)->allowed;
    }
}
