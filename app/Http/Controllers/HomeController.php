<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\FeaturedOfferGroups;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;
use App\Http\Middleware\TrackRecentView;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Strona główna: opis serwisu, działy sklepu, liczby z katalogu i cena Fishroom z ustawień. */
class HomeController
{
    public function __invoke(Request $request, Catalog $catalog, Settings $settings, ResolveAccess $access, ShopCatalog $shopCatalog, FeaturedOffers $featuredOffers, PublicServices $publicServices, ConsentState $consent): View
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

        return view('public.home', [
            'counts' => $counts,
            'shopDepartments' => $shopResolved !== null ? $shopResolved['tree'] : [],
            'totalShopOffers' => $shopResolved !== null ? $shopResolved['totalOffers'] : 0,
            'featuredOffers' => $featuredGroups,
            'newOffers' => $canPublicOffers ? $shopCatalog->listOffers(null, new OfferFilter(sort: OfferSort::Newest), perPage: 8)->items : [],
            'recentOffers' => $canPublicOffers && $recent !== [] ? $shopCatalog->forRecent($recent) : [],
            'canCart' => $user !== null && $access->handle($user, Feature::ShopCart)->allowed,
            'guest' => $user === null,
            'loginUrl' => route('login', ['wroc' => $request->getRequestUri()]),
            'totalServiceOffers' => $publicServices->totalActiveCount(),
            'price' => is_int($price) ? $this->price($price, (string) $currency, (array) $period) : null,
            'creatorEnabled' => (bool) $settings->get(SettingKey::CreatorEnabled),
            'advisorUrl' => match (true) {
                $access->handle($user, Feature::GuidedAdvisor)->allowed => route('advisor'),
                $access->handle($user, Feature::TankRanking)->allowed => route('advisor.tank'),
                default => route('drop.show'),
            },
        ]);
    }

    /** @param array<string, mixed> $period */
    private function price(int $grosze, string $currency, array $period): string
    {
        $amount = rtrim(rtrim(number_format($grosze / 100, 2, ',', ' '), '0'), ',');
        $unit = ['day' => 'dzień', 'month' => 'miesiąc'][$period['unit'] ?? ''] ?? null;

        return $amount.' '.($currency === 'PLN' ? 'zł' : $currency).($unit !== null && ($period['count'] ?? 1) === 1 ? ' / '.$unit : '');
    }
}
