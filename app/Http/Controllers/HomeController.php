<?php

namespace App\Http\Controllers;

use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\CityShopAlerts;
use App\Domain\Shops\Contracts\FeaturedOffers;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Contracts\ShopCatalog;
use App\Domain\Shops\Data\FeaturedOfferGroups;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;
use App\Http\Analytics\WebAnalytics;
use App\Http\Middleware\TrackRecentView;
use App\Http\UserLocationResolver;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Strona główna: opis serwisu, działy sklepu, okolica, liczby z katalogu i cena Fishroom z ustawień. */
class HomeController
{
    public function __invoke(
        Request $request,
        Catalog $catalog,
        Settings $settings,
        ResolveAccess $access,
        ShopCatalog $shopCatalog,
        FeaturedOffers $featuredOffers,
        PublicServices $publicServices,
        ConsentState $consent,
        PublicOffers $publicOffers,
        UserLocationResolver $locationResolver,
        CityShopAlerts $cityShopAlerts,
    ): View {
        $counts = [];
        foreach (Area::cases() as $area) {
            $counts[$area->value] = $catalog->count($area);
        }

        $user = $request->user();
        $personalization = $consent->allowsPersonalization($request);
        $recent = $personalization ? TrackRecentView::recent($request) : [];
        $activeCities = $locationResolver->allActiveCities();
        $resolvedLocation = $locationResolver->resolve($request, $activeCities, applyDefaultRadius: true);
        $userLocation = $resolvedLocation['location'];

        $userLocationCity = $userLocation !== null ? $userLocation->city : null;
        $featuredCity = $userLocationCity
            ?? ($user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null);
        $cookieCity = $request->cookie(ConsentState::CITY_COOKIE);
        if ($userLocation === null && $personalization && is_string($cookieCity) && trim($cookieCity) !== '') {
            $featuredCity = trim($cookieCity);
        }

        $canPublicOffers = $access->handle($user, Feature::PublicOffers)->allowed;
        $featuredGroups = $canPublicOffers
            ? $featuredOffers->forHome($featuredCity, $recent, $personalization)
            : new FeaturedOfferGroups([], [], $featuredCity, 30);

        $price = $settings->get(SettingKey::FishroomPrice);
        $period = $settings->get(SettingKey::FishroomPeriod);
        $currency = $settings->get(SettingKey::FishroomCurrency);
        $shopResolved = $shopCatalog->resolve();

        $nearby = [];
        $nearbyCards = [];
        $nearbyTitle = 'Oferty z wysyłką z całej Polski';

        if ($userLocation !== null && $canPublicOffers) {
            if ($userLocation->hasCoordinates()) {
                $sessionData = $request->session()->get(UserLocationResolver::SESSION_KEY);
                $explicitRadius = is_array($sessionData) && isset($sessionData['radius']) && is_numeric($sessionData['radius'])
                    ? (int) $sessionData['radius']
                    : ($resolvedLocation['fromQuery'] ? $userLocation->radiusKm : null);

                $radiiToTry = $explicitRadius !== null && $explicitRadius > 0
                    ? [$explicitRadius]
                    : [(int) $settings->get(SettingKey::HomeNearbyRadius), (int) $settings->get(SettingKey::HomeNearbyFallbackRadius)];

                foreach (array_values(array_unique($radiiToTry)) as $radius) {
                    $nearby = $publicOffers->nearbyPickup((float) $userLocation->latitude, (float) $userLocation->longitude, $radius, 8);
                    if ($nearby !== []) {
                        $nearbyTitle = "Odbiór osobisty do {$radius} km";
                        break;
                    }
                }

                $nearbyThumbs = $nearby === [] ? [] : $catalog->offerThumbnails(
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
            } elseif ($userLocation->city !== null && ! $userLocation->unknown) {
                $cityOffers = $shopCatalog->listOffers(null, new OfferFilter(city: $userLocation->city), perPage: 8)->items;
                if ($cityOffers !== []) {
                    $nearbyTitle = 'Oferty w mieście '.$userLocation->city;
                    foreach ($cityOffers as $card) {
                        $nearbyCards[] = ['offer' => $card->offer, 'name' => $card->recordName, 'thumbnail' => $card->thumbnailUrl, 'distance' => null];
                    }
                }
            }
        }

        $shippingOffers = $nearbyCards === [] && $canPublicOffers
            ? $shopCatalog->listOffers(null, new OfferFilter(shippingOnly: true), perPage: 8)->items
            : [];

        $shippingFallback = $userLocation !== null && $nearbyCards === [] && $shippingOffers !== [];
        if ($shippingFallback) {
            $nearbyTitle = 'W Twojej okolicy brak ofert, oto oferty z wysyłką';
        } elseif ($userLocation !== null && $nearbyCards === [] && $shippingOffers === []) {
            $nearbyTitle = 'W Twojej okolicy brak ofert';
        }

        $cityAlertCity = $resolvedLocation['unknownCity']
            ?? $userLocationCity
            ?? ($user !== null && trim((string) $user->city) !== '' ? trim((string) $user->city) : null);

        $cityAlertRequested = $user !== null && $cityAlertCity !== null
            && $cityShopAlerts->hasForUser($user->id, $cityAlertCity);

        app(WebAnalytics::class)->record(FunnelEvent::HomeVisit, request: $request);

        return view('public.home', [
            'counts' => $counts,
            'shopDepartments' => $shopResolved !== null ? $shopResolved['tree'] : [],
            'totalShopOffers' => $shopResolved !== null ? $shopResolved['totalOffers'] : 0,
            'featuredOffers' => $featuredGroups,
            'location' => $userLocation?->toSessionArray(),
            'userLocation' => $userLocation,
            'activeCities' => $activeCities,
            'radiusOptions' => $resolvedLocation['radiusOptions'],
            'canSaveAsUserCity' => $resolvedLocation['canSaveAsUserCity'],
            'unknownCityMessage' => $resolvedLocation['unknownCityMessage'],
            'nearbyTitle' => $nearbyTitle,
            'nearbyCards' => $nearbyCards,
            'shippingOffers' => $shippingOffers,
            'shippingFallback' => $shippingFallback,
            'showCityAlert' => $userLocation !== null && $nearbyCards === [],
            'cityAlertCity' => $cityAlertCity,
            'cityAlertRequested' => $cityAlertRequested,
            'newOffers' => $canPublicOffers ? $shopCatalog->listOffers(null, new OfferFilter(sort: OfferSort::Newest), perPage: 8)->items : [],
            'recentOffers' => $canPublicOffers && $recent !== [] ? $shopCatalog->forRecent($recent) : [],
            'canCart' => $user !== null && $access->handle($user, Feature::ShopCart)->allowed,
            'guest' => $user === null,
            'loginUrl' => route('login', ['wroc' => $request->getRequestUri()]),
            'totalServiceOffers' => $publicServices->totalActiveCount(),
            'price' => is_int($price) ? $this->price($price, (string) $currency, (array) $period) : null,
            'guidedForTank' => (bool) $settings->get(SettingKey::GuidedAdvisorForTank),
            'creatorEnabled' => (bool) $settings->get(SettingKey::CreatorEnabled),
            'planLimits' => [
                'tank' => $settings->get(SettingKey::TankLimit)['tank'] ?? 1,
                'history_days' => $settings->get(SettingKey::MeasurementHistoryDays)['tank'] ?? 30,
                'reminders' => $settings->get(SettingKey::ReminderLimit)['tank'] ?? 3,
                'supplies' => $settings->get(SettingKey::Supplies)['tank'] ?? 5,
                'assistant_daily' => $settings->get(SettingKey::AssistantDailyLimit)['tank'] ?? 3,
                'trial_days' => (int) $settings->get(SettingKey::ProTrialDays),
            ],
            'advisorUrl' => $user !== null && $access->handle($user, Feature::TankRanking)->allowed && Tank::ownedBy($user)->exists()
                ? route('advisor.tank') : route('drop.show'),
        ]);
    }

    public function location(
        Request $request,
        UserLocationResolver $locationResolver,
        ConsentState $consent,
    ): JsonResponse|RedirectResponse {
        $returnTo = self::safeReturnTo($request->input('return_to'));
        $cookieToAttach = null;

        if ($request->boolean('clear')) {
            $request->session()->forget(UserLocationResolver::SESSION_KEY);
            $request->session()->put(UserLocationResolver::CLEARED_SESSION_KEY, true);
            if ($request->cookies->has(ConsentState::CITY_COOKIE) || $consent->allowsPersonalization($request)) {
                $cookieToAttach = cookie()->forget(ConsentState::CITY_COOKIE);
            }

            $response = $request->expectsJson()
                ? response()->json(['ok' => true, 'location' => null])
                : redirect()->to(self::stripLocationParams($returnTo));

            return $cookieToAttach !== null ? $response->withCookie($cookieToAttach) : $response;
        }

        $radius = UserLocationResolver::parseRadiusKm($request->input('radius'));

        if ($request->filled('lat') || $request->filled('lng')) {
            $data = $request->validate([
                'lat' => ['required', 'numeric', 'between:-90,90'],
                'lng' => ['required', 'numeric', 'between:-180,180'],
                'radius' => ['nullable', 'integer', 'min:1', 'max:500'],
            ]);

            $loc = $locationResolver->buildCoordsLocation(
                (float) $data['lat'],
                (float) $data['lng'],
                $radius,
            );
            $request->session()->put(UserLocationResolver::SESSION_KEY, $loc->toSessionArray());
            $request->session()->forget(UserLocationResolver::CLEARED_SESSION_KEY);

            return $request->expectsJson()
                ? response()->json(['ok' => true, 'location' => $loc->toSessionArray()])
                : redirect()->to(self::stripLocationParams($returnTo));
        }

        $rawCity = is_string($request->input('city')) ? trim($request->input('city')) : '';
        if ($rawCity === '') {
            $request->session()->forget(UserLocationResolver::SESSION_KEY);
            $request->session()->put(UserLocationResolver::CLEARED_SESSION_KEY, true);
            if ($request->cookies->has(ConsentState::CITY_COOKIE) || $consent->allowsPersonalization($request)) {
                $cookieToAttach = cookie()->forget(ConsentState::CITY_COOKIE);
            }

            $response = $request->expectsJson()
                ? response()->json(['ok' => true, 'location' => null])
                : redirect()->to(self::stripLocationParams($returnTo));

            return $cookieToAttach !== null ? $response->withCookie($cookieToAttach) : $response;
        }

        $activeCities = $locationResolver->allActiveCities();
        $matched = $locationResolver->matchActiveCity($rawCity, $activeCities);

        if ($matched === null) {
            $message = UserLocationResolver::UNKNOWN_CITY_MESSAGE;
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => $message,
                    'errors' => ['city' => [$message]],
                ], 422);
            }

            return redirect()->to($returnTo)
                ->withErrors(['city' => $message], 'locationPicker')
                ->withInput(['city' => $rawCity]);
        }

        $loc = $locationResolver->buildCityLocation($matched, $radius);
        $request->session()->put(UserLocationResolver::SESSION_KEY, $loc->toSessionArray());
        $request->session()->forget(UserLocationResolver::CLEARED_SESSION_KEY);

        if ($consent->allowsPersonalization($request)) {
            $cookieToAttach = cookie(ConsentState::CITY_COOKIE, $matched, $consent->ttlDays() * 1440);
        }

        $targetUrl = self::stripLocationParams($returnTo);
        $response = $request->expectsJson()
            ? response()->json(['ok' => true, 'location' => $loc->toSessionArray()])
            : redirect()->to($targetUrl);

        return $cookieToAttach !== null ? $response->withCookie($cookieToAttach) : $response;
    }

    private static function safeReturnTo(mixed $raw): string
    {
        if (! is_string($raw)) {
            return route('home');
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || ! str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return route('home');
        }

        return $trimmed;
    }

    private static function stripLocationParams(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return $url;
        }

        $path = $parts['path'] ?? '/';
        if (! isset($parts['query'])) {
            return $path;
        }

        parse_str($parts['query'], $query);
        unset($query['miasto'], $query['promien'], $query['page']);

        return $query === [] ? $path : $path.'?'.http_build_query($query);
    }

    /** @param array<string, mixed> $period */
    private function price(int $grosze, string $currency, array $period): string
    {
        $amount = rtrim(rtrim(number_format($grosze / 100, 2, ',', ' '), '0'), ',');
        $unit = ['day' => 'dzień', 'month' => 'miesiąc'][$period['unit'] ?? ''] ?? null;

        return $amount."\u{00A0}".($currency === 'PLN' ? 'zł' : $currency).($unit !== null && ($period['count'] ?? 1) === 1 ? ' / '.$unit : '');
    }
}
