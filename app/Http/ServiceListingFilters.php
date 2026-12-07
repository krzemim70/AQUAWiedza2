<?php

namespace App\Http;

use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\OfferAvailability;
use App\Domain\Shops\Services\Data\ServiceFilter;
use App\Domain\Shops\Services\Models\ServiceMode;
use Illuminate\Http\Request;

/**
 * Adapter HTTP budujący stan filtrów okolicy (miasto z URL -> konto -> ciasteczko po zgodzie, promień),
 * trybu realizacji, ceny, sortowania i SEO dla `/sklep/uslugi*`.
 */
final class ServiceListingFilters
{
    /** @var list<int> */
    private const RADIUS_PRESETS = [10, 25, 50, 100];

    private const MAX_RADIUS_KM = 500;

    public function __construct(
        private PublicServices $services,
        private ConsentState $consent,
    ) {}

    public function fromRequest(Request $request, string $baseUrl): ServiceListingFilterState
    {
        $cities = $this->services->activeCities();

        $implicitCity = '';
        $userCity = trim((string) ($request->user()->city ?? ''));
        if ($userCity !== '') {
            $implicitCity = $userCity;
        } elseif ($this->consent->allowsPersonalization($request)) {
            $rawCookieCity = $request->cookie(ConsentState::CITY_COOKIE);
            if (is_string($rawCookieCity) && trim($rawCookieCity) !== '') {
                $implicitCity = trim($rawCookieCity);
            }
        }

        $filterCity = null;
        if ($request->query->has('miasto')) {
            $rawCity = $request->query('miasto');
            $trimmed = is_string($rawCity) ? trim($rawCity) : '';
            if ($trimmed !== '' && mb_strtolower($trimmed) !== 'wszystkie') {
                $filterCity = $trimmed;
            }
        } elseif ($implicitCity !== '') {
            $filterCity = $implicitCity;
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

        $radiusOptions = self::RADIUS_PRESETS;
        $radiusKm = null;
        if ($selectedCity !== null) {
            $parsedRadius = self::parseRadiusKm($request->query('promien'));
            if ($parsedRadius !== null) {
                $radiusKm = $parsedRadius;
                if (! in_array($radiusKm, $radiusOptions, true)) {
                    $radiusOptions[] = $radiusKm;
                    sort($radiusOptions, SORT_NUMERIC);
                }
            }
        }

        $rawMode = $request->query('tryb');
        $mode = is_string($rawMode) ? ServiceMode::tryFrom(trim($rawMode)) : null;

        $minPriceGrosze = ListingFilters::parsePriceGrosze($request->query('cena_od'));
        $maxPriceGrosze = ListingFilters::parsePriceGrosze($request->query('cena_do'));

        $rawSort = $request->query('sortuj');
        $sort = is_string($rawSort) ? (OfferSort::tryFrom(trim($rawSort)) ?? OfferSort::Relevance) : OfferSort::Relevance;

        $filter = new ServiceFilter(
            city: $selectedCity,
            radiusKm: $radiusKm,
            mode: $mode,
            minPriceGrosze: $minPriceGrosze,
            maxPriceGrosze: $maxPriceGrosze,
            sort: $sort,
        );

        $minPriceInput = $minPriceGrosze !== null ? self::formatInputPrice($minPriceGrosze) : '';
        $maxPriceInput = $maxPriceGrosze !== null ? self::formatInputPrice($maxPriceGrosze) : '';
        $allCitiesValue = $implicitCity !== '' ? 'wszystkie' : '';

        $baseParams = [];
        if ($selectedCity !== null) {
            $baseParams['miasto'] = $selectedCity;
        } elseif ($implicitCity !== '') {
            $baseParams['miasto'] = 'wszystkie';
        }
        if ($radiusKm !== null) {
            $baseParams['promien'] = (string) $radiusKm;
        }
        if ($mode !== null) {
            $baseParams['tryb'] = $mode->value;
        }
        if ($minPriceInput !== '') {
            $baseParams['cena_od'] = $minPriceInput;
        }
        if ($maxPriceInput !== '') {
            $baseParams['cena_do'] = $maxPriceInput;
        }
        if ($sort !== OfferSort::Relevance) {
            $baseParams['sortuj'] = $sort->value;
        }

        $activeChips = [];
        if ($selectedCity !== null) {
            $params = $baseParams;
            unset($params['promien']);
            if ($implicitCity !== '') {
                $params['miasto'] = 'wszystkie';
            } else {
                unset($params['miasto']);
            }
            $activeChips[] = [
                'key' => 'miasto',
                'label' => 'Miasto: '.$selectedCity,
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($selectedCity !== null && $radiusKm !== null) {
            $params = $baseParams;
            unset($params['promien']);
            $activeChips[] = [
                'key' => 'promien',
                'label' => 'Promień: do '.$radiusKm.' km',
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($mode !== null) {
            $params = $baseParams;
            unset($params['tryb']);
            $activeChips[] = [
                'key' => 'tryb',
                'label' => 'Tryb: '.$mode->label(),
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($minPriceGrosze !== null) {
            $params = $baseParams;
            unset($params['cena_od']);
            $activeChips[] = [
                'key' => 'cena_od',
                'label' => 'Cena od '.self::formatDisplayPrice($minPriceGrosze),
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($maxPriceGrosze !== null) {
            $params = $baseParams;
            unset($params['cena_do']);
            $activeChips[] = [
                'key' => 'cena_do',
                'label' => 'Cena do '.self::formatDisplayPrice($maxPriceGrosze),
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        $clearParams = [];
        if ($implicitCity !== '') {
            $clearParams['miasto'] = 'wszystkie';
        }
        $clearUrl = self::buildUrl($baseUrl, $clearParams);

        $filterHiddenParams = $baseParams;
        unset($filterHiddenParams['sortuj']);

        $rawPage = $request->query('page');
        $page = is_scalar($rawPage) && ctype_digit((string) $rawPage) && (int) $rawPage >= 1
            ? (int) $rawPage
            : 1;

        $hasExplicitFiltersOrSort = self::hasNonEmptyQuery($request, 'miasto')
            || self::hasNonEmptyQuery($request, 'promien')
            || self::hasNonEmptyQuery($request, 'tryb')
            || self::hasNonEmptyQuery($request, 'cena_od')
            || self::hasNonEmptyQuery($request, 'cena_do')
            || self::hasNonEmptyQuery($request, 'sortuj');

        $canonicalUrl = $page > 1 ? $baseUrl.'?page='.$page : $baseUrl;

        return new ServiceListingFilterState(
            filter: $filter,
            selectedCity: $selectedCity,
            selectedCityValue: $selectedCity ?? $allCitiesValue,
            cities: $cities,
            radiusOptions: $radiusOptions,
            minPriceInput: $minPriceInput,
            maxPriceInput: $maxPriceInput,
            activeChips: $activeChips,
            clearUrl: $clearUrl,
            hasExplicitFiltersOrSort: $hasExplicitFiltersOrSort,
            page: $page,
            canonicalUrl: $canonicalUrl,
            baseUrl: $baseUrl,
            allCitiesValue: $allCitiesValue,
            filterHiddenParams: $filterHiddenParams,
        );
    }

    private static function parseRadiusKm(mixed $raw): ?int
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $trimmed = trim((string) $raw);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        $value = (int) $trimmed;
        if ($value < 1) {
            return null;
        }

        return min($value, self::MAX_RADIUS_KM);
    }

    private static function hasNonEmptyQuery(Request $request, string $key): bool
    {
        if (! $request->query->has($key)) {
            return false;
        }

        $value = $request->query($key);

        return is_scalar($value) && trim((string) $value) !== '';
    }

    private static function formatInputPrice(int $grosze): string
    {
        if ($grosze % 100 === 0) {
            return (string) intdiv($grosze, 100);
        }

        return number_format($grosze / 100, 2, ',', '');
    }

    private static function formatDisplayPrice(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
    }

    /** @param array<string, string> $params */
    private static function buildUrl(string $baseUrl, array $params): string
    {
        if ($params === []) {
            return $baseUrl;
        }

        return $baseUrl.'?'.http_build_query($params);
    }
}
