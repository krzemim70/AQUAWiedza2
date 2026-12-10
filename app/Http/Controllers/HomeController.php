<?php

namespace App\Http\Controllers;

use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\FeaturedOfferGroups;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;
use App\Http\Middleware\TrackRecentView;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Strona główna: opis serwisu, działy sklepu, liczby z katalogu i cena Fishroom z ustawień. */
class HomeController
{
    public function __invoke(Request $request, Catalog $catalog, Settings $settings, ResolveAccess $access, ShopCatalog $shopCatalog, FeaturedOffers $featuredOffers, PublicServices $publicServices, ConsentState $consent, PublicOffers $publicOffers): View
    {
        $counts = [];
        foreach (Area::cases() as $area) {
            $counts[$area->value] = $catalog->count($area);
        }

        $user = $request->user();
        $userCity = $user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null;
        $personalization = $consent->allowsPersonalization($request);
        $recent = $personalization ? TrackRecentView::recent($request) : [];
        $cookieCity = $request->cookie(ConsentState::CITY_COOKIE);
        if ($personalization && is_string($cookieCity) && trim($cookieCity) !== '') {
            $userCity = trim($cookieCity);
        }
        $canPublicOffers = $access->handle($user, Feature::PublicOffers)->allowed;
        $featuredGroups = $canPublicOffers
            ? $featuredOffers->forHome($userCity, $recent, $personalization)
            : new FeaturedOfferGroups([], [], $userCity, 30);

        $price = $settings->get(SettingKey::FishroomPrice);
        $period = $settings->get(SettingKey::FishroomPeriod);
        $currency = $settings->get(SettingKey::FishroomCurrency);
        $shopResolved = $shopCatalog->resolve();
        $location = $request->session()->get('home_location');
        if ($location === null && ! $request->session()->get('home_location_cleared', false) && $user !== null && trim((string) $user->city) !== '') {
            $location = $publicOffers->cityLocation(trim((string) $user->city));
        }
        $nearby = [];
        $nearbyTitle = 'Oferty z wysyłką z całej Polski';
        if (is_array($location) && $canPublicOffers) {
            foreach ([SettingKey::HomeNearbyRadius, SettingKey::HomeNearbyFallbackRadius] as $radiusKey) {
                $radius = (int) $settings->get($radiusKey);
                $nearby = $publicOffers->nearbyPickup((float) $location['lat'], (float) $location['lng'], $radius, 8);
                if ($nearby !== []) {
                    $nearbyTitle = "Odbiór osobisty do $radius km";
                    break;
                }
            }
        }
        $nearbyCards = [];
        if ($nearby !== []) {
            $nearbyThumbs = $catalog->offerThumbnails(
                array_map(
                    static fn (array $item): array => [
                        'area' => $item['offer']->area,
                        'legacy_id' => $item['offer']->legacyId,
                        'shop_id' => $item['offer']->shopId,
                    ],
                    $nearby,
                ),
            );
            foreach ($nearby as $item) {
                $offer = $item['offer'];
                $name = $catalog->labels($offer->area, [$offer->legacyId])[$offer->legacyId] ?? '';
                $photo = $nearbyThumbs[$offer->area->value.':'.$offer->legacyId.':'.$offer->shopId] ?? null;
                $nearbyCards[] = [
                    'offer' => $offer,
                    'name' => $name,
                    'thumbnail' => $photo['url'] ?? null,
                    'thumbnail_is_fallback' => $photo['is_fallback'] ?? false,
                    'distance' => $item['distance'],
                ];
            }
        }

        return view('public.home', [
            'counts' => $counts,
            'shopDepartments' => $shopResolved !== null ? $shopResolved['tree'] : [],
            'totalShopOffers' => $shopResolved !== null ? $shopResolved['totalOffers'] : 0,
            'featuredOffers' => $featuredGroups,
            'location' => is_array($location) ? $location : null,
            'nearbyTitle' => $nearbyTitle,
            'nearbyCards' => $nearbyCards,
            'shippingOffers' => $nearby === [] && $canPublicOffers ? $shopCatalog->listOffers(null, new OfferFilter(shippingOnly: true), perPage: 8)->items : [],
            'newOffers' => $canPublicOffers ? $shopCatalog->listOffers(null, new OfferFilter(sort: OfferSort::Newest), perPage: 8)->items : [],
            'recentOffers' => $canPublicOffers && $recent !== [] ? $shopCatalog->forRecent($recent) : [],
            'canCart' => $user !== null && $access->handle($user, Feature::ShopCart)->allowed,
            'guest' => $user === null,
            'loginUrl' => route('login', ['wroc' => $request->getRequestUri()]),
            'totalServiceOffers' => $publicServices->totalActiveCount(),
            'price' => is_int($price) ? $this->price($price, (string) $currency, (array) $period) : null,
            'guidedForTank' => (bool) $settings->get(SettingKey::GuidedAdvisorForTank),
            'creatorEnabled' => (bool) $settings->get(SettingKey::CreatorEnabled),
            'advisorUrl' => $user !== null && $access->handle($user, Feature::TankRanking)->allowed && Tank::ownedBy($user)->exists()
                ? route('advisor.tank') : route('drop.show'),
        ]);
    }

    public function location(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->boolean('clear')) {
            $request->session()->forget('home_location');
            $request->session()->put('home_location_cleared', true);
        } else {
            $data = $request->validate(['lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180']]);
            $request->session()->put('home_location', ['lat' => round((float) $data['lat'], 2), 'lng' => round((float) $data['lng'], 2), 'label' => 'Twoja lokalizacja']);
            $request->session()->forget('home_location_cleared');
        }

        return $request->expectsJson() ? response()->json(['ok' => true]) : redirect()->route('home');
    }

    /** @param array<string, mixed> $period */
    private function price(int $grosze, string $currency, array $period): string
    {
        $amount = rtrim(rtrim(number_format($grosze / 100, 2, ',', ' '), '0'), ',');
        $unit = ['day' => 'dzień', 'month' => 'miesiąc'][$period['unit'] ?? ''] ?? null;

        return $amount."\u{00A0}".($currency === 'PLN' ? 'zł' : $currency).($unit !== null && ($period['count'] ?? 1) === 1 ? ' / '.$unit : '');
    }
}
