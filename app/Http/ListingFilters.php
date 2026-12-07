<?php

namespace App\Http;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\OfferAvailability;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Adapter HTTP budujący stan filtrów, sortowania, etykiet i paginacji dla list ofert (/szukaj, /promocje).
 */
final class ListingFilters
{
    private const MAX_PRICE_GROSZE = 100000000;

    public function __construct(
        private PublicOffers $offers,
        private Settings $settings,
    ) {}

    public function fromRequest(
        Request $request,
        string $baseUrl,
        bool $defaultUserCity = false,
        string $queryPhrase = '',
        bool $allowAreaFilter = true,
        ?int $shopId = null,
    ): ListingFilterState {
        $cities = $this->offers->activeCities($shopId);
        $userCity = $defaultUserCity ? trim((string) ($request->user()->city ?? '')) : '';
        $filterCity = null;

        if ($request->query->has('miasto')) {
            $rawCity = $request->query('miasto');
            $trimmed = is_string($rawCity) ? trim($rawCity) : '';
            if ($trimmed !== '' && mb_strtolower($trimmed) !== 'wszystkie') {
                $filterCity = $trimmed;
            }
        } elseif ($userCity !== '') {
            $filterCity = $userCity;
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

        $rawArea = $allowAreaFilter ? $request->query('obszar') : null;
        $selectedArea = is_string($rawArea) ? Area::tryFrom(trim($rawArea)) : null;

        $inStockOnly = self::parseBool($request->query('na_stanie'));
        $deliveryOnly = self::parseBool($request->query('dowoz'));
        $shippingOnly = self::parseBool($request->query('wysylka'));

        $minPriceGrosze = self::parsePriceGrosze($request->query('cena_od'));
        $maxPriceGrosze = self::parsePriceGrosze($request->query('cena_do'));

        $rawSort = $request->query('sortuj');
        $sort = is_string($rawSort) ? (OfferSort::tryFrom(trim($rawSort)) ?? OfferSort::Relevance) : OfferSort::Relevance;

        $filter = new OfferFilter(
            city: $selectedCity,
            area: $selectedArea,
            inStockOnly: $inStockOnly,
            deliveryOnly: $deliveryOnly,
            shippingOnly: $shippingOnly,
            minPriceGrosze: $minPriceGrosze,
            maxPriceGrosze: $maxPriceGrosze,
            sort: $sort,
            shopId: $shopId,
        );

        $minPriceInput = $minPriceGrosze !== null ? self::formatInputPrice($minPriceGrosze) : '';
        $maxPriceInput = $maxPriceGrosze !== null ? self::formatInputPrice($maxPriceGrosze) : '';

        $baseParams = [];
        if ($queryPhrase !== '') {
            $baseParams['q'] = $queryPhrase;
        }
        if ($selectedCity !== null) {
            $baseParams['miasto'] = $selectedCity;
        } elseif ($defaultUserCity && $userCity !== '') {
            $baseParams['miasto'] = 'wszystkie';
        }
        if ($selectedArea !== null) {
            $baseParams['obszar'] = $selectedArea->value;
        }
        if ($inStockOnly) {
            $baseParams['na_stanie'] = '1';
        }
        if ($deliveryOnly) {
            $baseParams['dowoz'] = '1';
        }
        if ($shippingOnly) {
            $baseParams['wysylka'] = '1';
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
            if ($defaultUserCity && $userCity !== '') {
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

        if ($selectedArea !== null) {
            $params = $baseParams;
            unset($params['obszar']);
            $activeChips[] = [
                'key' => 'obszar',
                'label' => 'Obszar: '.$selectedArea->label(),
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($inStockOnly) {
            $params = $baseParams;
            unset($params['na_stanie']);
            $activeChips[] = [
                'key' => 'na_stanie',
                'label' => 'Na stanie',
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($deliveryOnly) {
            $params = $baseParams;
            unset($params['dowoz']);
            $activeChips[] = [
                'key' => 'dowoz',
                'label' => 'Dowóz',
                'removeUrl' => self::buildUrl($baseUrl, $params),
            ];
        }

        if ($shippingOnly) {
            $params = $baseParams;
            unset($params['wysylka']);
            $activeChips[] = [
                'key' => 'wysylka',
                'label' => 'Wysyłka',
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
        if ($queryPhrase !== '') {
            $clearParams['q'] = $queryPhrase;
        }
        if ($defaultUserCity && $userCity !== '') {
            $clearParams['miasto'] = 'wszystkie';
        }
        $clearUrl = self::buildUrl($baseUrl, $clearParams);

        $filterHiddenParams = $baseParams;
        unset($filterHiddenParams['sortuj']);

        $queryHiddenParams = $baseParams;
        unset($queryHiddenParams['q']);

        $rawPage = $request->query('page');
        $page = is_scalar($rawPage) && ctype_digit((string) $rawPage) && (int) $rawPage >= 1
            ? (int) $rawPage
            : 1;

        $hasExplicitFiltersOrSort = $queryPhrase !== ''
            || self::hasNonEmptyQuery($request, 'miasto')
            || self::hasNonEmptyQuery($request, 'obszar')
            || $inStockOnly
            || $deliveryOnly
            || $shippingOnly
            || self::hasNonEmptyQuery($request, 'cena_od')
            || self::hasNonEmptyQuery($request, 'cena_do')
            || self::hasNonEmptyQuery($request, 'sortuj');

        $canonicalUrl = $page > 1 ? $baseUrl.'?page='.$page : $baseUrl;

        return new ListingFilterState(
            filter: $filter,
            selectedCity: $selectedCity,
            selectedCityValue: $selectedCity ?? 'wszystkie',
            cities: $cities,
            minPriceInput: $minPriceInput,
            maxPriceInput: $maxPriceInput,
            activeChips: $activeChips,
            clearUrl: $clearUrl,
            hasExplicitFiltersOrSort: $hasExplicitFiltersOrSort,
            page: $page,
            canonicalUrl: $canonicalUrl,
            baseUrl: $baseUrl,
            query: $queryPhrase,
            filterHiddenParams: $filterHiddenParams,
            queryHiddenParams: $queryHiddenParams,
        );
    }

    public function perPage(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['per_page'] ?? 24));
    }

    public function shopPerPage(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['shop_per_page'] ?? 12));
    }

    /**
     * @template TItem
     *
     * @param  list<TItem>  $items
     * @return LengthAwarePaginator<int, TItem>
     */
    public function paginate(array $items, int $page, string $path, ?int $perPage = null): LengthAwarePaginator
    {
        $perPage = max(1, $perPage ?? $this->perPage());
        $page = max(1, $page);
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return (new LengthAwarePaginator(
            items: $slice,
            total: count($items),
            perPage: $perPage,
            currentPage: $page,
            options: ['path' => $path],
        ))->withQueryString();
    }

    public static function parsePriceGrosze(mixed $raw): ?int
    {
        if (! is_scalar($raw)) {
            return null;
        }

        $normalized = str_replace(["\u{00A0}", ' '], '', trim((string) $raw));
        if ($normalized === '') {
            return null;
        }

        $normalized = str_replace(',', '.', $normalized);
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $normalized) !== 1) {
            return null;
        }

        $grosze = (int) round((float) $normalized * 100);

        return min($grosze, self::MAX_PRICE_GROSZE);
    }

    private static function parseBool(mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }

        if (! is_scalar($raw)) {
            return false;
        }

        return in_array(mb_strtolower(trim((string) $raw)), ['1', 'true', 'on', 'tak'], true);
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
