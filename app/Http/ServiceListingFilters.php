<?php

namespace App\Http;

use App\Domain\Shops\Contracts\PublicServices;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Services\Data\ServiceFilter;
use App\Domain\Shops\Services\Models\ServiceMode;
use Illuminate\Http\Request;

/**
 * Adapter HTTP budujący stan filtrów okolicy (URL > sesja > ciasteczko po zgodzie > konto),
 * trybu realizacji, ceny, sortowania i SEO dla `/sklep/uslugi*`.
 */
final class ServiceListingFilters
{
    public function __construct(
        private PublicServices $services,
        private UserLocationResolver $locationResolver,
    ) {}

    public function fromRequest(Request $request, string $baseUrl): ServiceListingFilterState
    {
        $cities = $this->services->activeCities();

        $resolved = $this->locationResolver->resolve(
            request: $request,
            activeCities: $cities,
            applyDefaultRadius: false,
            allowSessionAndCookie: true,
            allowUserCity: true,
        );

        $location = $resolved['location'];
        $selectedCity = $location?->city;
        $radiusKm = $location?->radiusKm;

        if ($selectedCity !== null && ! in_array($selectedCity, $cities, true)) {
            $cities[] = $selectedCity;
            sort($cities, SORT_STRING);
        }

        $radiusOptions = $resolved['radiusOptions'];

        $rawMode = $request->query('tryb');
        $mode = is_string($rawMode) ? ServiceMode::tryFrom(trim($rawMode)) : null;

        $minPriceGrosze = ListingFilters::parsePriceGrosze($request->query('cena_od'));
        $maxPriceGrosze = ListingFilters::parsePriceGrosze($request->query('cena_do'));

        $hasCoordinates = $location !== null && $location->hasCoordinates();
        $availableSorts = OfferSort::available($hasCoordinates);

        $rawSort = $request->query('sortuj');
        $sort = is_string($rawSort) ? (OfferSort::tryFrom(trim($rawSort)) ?? OfferSort::Relevance) : OfferSort::Relevance;
        if ($sort === OfferSort::Nearest && ! $hasCoordinates) {
            $sort = OfferSort::Relevance;
        }

        $filter = new ServiceFilter(
            city: $selectedCity,
            radiusKm: $radiusKm,
            mode: $mode,
            minPriceGrosze: $minPriceGrosze,
            maxPriceGrosze: $maxPriceGrosze,
            sort: $sort,
            latitude: $location?->latitude,
            longitude: $location?->longitude,
        );

        $minPriceInput = $minPriceGrosze !== null ? self::formatInputPrice($minPriceGrosze) : '';
        $maxPriceInput = $maxPriceGrosze !== null ? self::formatInputPrice($maxPriceGrosze) : '';
        $hasImplicitDefault = $resolved['hasImplicitDefault'];
        $allCitiesValue = $hasImplicitDefault ? 'wszystkie' : '';

        $baseParams = [];
        if ($selectedCity !== null) {
            $baseParams['miasto'] = $selectedCity;
        } elseif ($hasImplicitDefault && $resolved['explicitlyCleared']) {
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
        if ($location !== null) {
            $params = $baseParams;
            unset($params['promien']);
            if ($hasImplicitDefault) {
                $params['miasto'] = 'wszystkie';
            } else {
                unset($params['miasto']);
            }
            $activeChips[] = [
                'key' => 'miasto',
                'label' => $location->isBrowserCoords()
                    ? 'Okolica: '.$location->label.($radiusKm !== null ? ', '.$radiusKm.' km' : '')
                    : 'Miasto: '.$location->label,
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
        if ($hasImplicitDefault) {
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
            location: $location,
            selectedRadius: $radiusKm,
            unknownCityMessage: $resolved['unknownCityMessage'],
            unknownCity: $resolved['unknownCity'],
            canSaveAsUserCity: $resolved['canSaveAsUserCity'],
            availableSorts: $availableSorts,
        );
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
