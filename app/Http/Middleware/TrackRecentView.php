<?php

namespace App\Http\Middleware;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Http\Analytics\WebAnalytics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackRecentView
{
    public function __construct(private ConsentState $consent, private Settings $settings, private PublicOffers $offers) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $analyticsSessionId = $request->attributes->get(WebAnalytics::ATTR_NEW_SESSION_COOKIE);
        if (is_string($analyticsSessionId) && $analyticsSessionId !== '') {
            $response->headers->setCookie(cookie(ConsentState::STATISTICS_COOKIE, $analyticsSessionId, $this->consent->ttlDays() * 1440));
        }

        if (! $request->isMethod('GET') || ! $response->isSuccessful() || ! $this->consent->allowsPersonalization($request)) {
            return $response;
        }

        $area = null;
        $id = null;
        if ($request->routeIs('catalog.show')) {
            $area = $request->route('area');
            $area = $area instanceof Area ? $area : (is_string($area) ? Area::tryFrom($area) : null);
            $id = $request->route('id');
        } elseif ($request->routeIs('offers.show')) {
            $offerId = $request->route('id');
            $offer = is_numeric($offerId) ? ($this->offers->forOffers([(int) $offerId])[(int) $offerId] ?? null) : null;
            $area = $offer?->area;
            $id = $offer?->legacyId;
        }
        if ($area instanceof Area && is_string($id) && $id !== '') {
            $recent = self::recent($request);
            $key = $area->value.':'.$id;
            $config = (array) $this->settings->get(SettingKey::ListingConfig);
            $recent = array_slice(array_values(array_unique([$key, ...$recent])), 0, max(1, (int) ($config['recent_views_limit'] ?? 10)));
            $response->headers->setCookie(cookie(ConsentState::RECENT_COOKIE, json_encode($recent), $this->consent->ttlDays() * 1440));
        }

        if ($request->routeIs('shop.*', 'services.*', 'promotions.*', 'catalog.search') && $request->query->has('miasto')) {
            $city = $request->query('miasto');
            if (is_string($city) && mb_strtolower(trim($city)) === 'wszystkie') {
                $response->headers->setCookie(cookie()->forget(ConsentState::CITY_COOKIE));
            } elseif (is_string($city) && trim($city) !== '' && mb_strlen($city) <= 100) {
                $response->headers->setCookie(cookie(ConsentState::CITY_COOKIE, trim($city), $this->consent->ttlDays() * 1440));
            }
        } elseif (! $request->cookies->has(ConsentState::CITY_COOKIE) && ! ($request->hasSession() && $request->session()->get('home_location_cleared', false))) {
            $city = trim((string) ($request->user()->city ?? ''));
            if ($city !== '') {
                $response->headers->setCookie(cookie(ConsentState::CITY_COOKIE, $city, $this->consent->ttlDays() * 1440));
            }
        }

        return $response;
    }

    /** @return list<string> */
    public static function recent(Request $request): array
    {
        $raw = $request->cookie(ConsentState::RECENT_COOKIE);
        $items = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($items)) {
            return [];
        }

        return array_values(array_filter($items, static function ($item): bool {
            if (! is_string($item) || strlen($item) > 150 || ! str_contains($item, ':')) {
                return false;
            }
            [$area, $id] = explode(':', $item, 2);

            return Area::tryFrom($area) !== null && $id !== '';
        }));
    }
}
