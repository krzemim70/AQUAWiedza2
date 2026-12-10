<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Data\ShopRating;
use App\Domain\Shops\GeoDistance;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\OfferAvailability;
use App\Domain\Shops\Services\Data\PublicService;
use App\Domain\Shops\Services\Data\PublicServicePhoto;
use App\Domain\Shops\Services\Data\ServiceCategorySummary;
use App\Domain\Shops\Services\Data\ServiceFilter;
use App\Domain\Shops\Services\Data\ServiceListingPage;
use App\Domain\Shops\Services\Data\ServiceLookupResult;
use App\Domain\Shops\Services\Data\ServiceLookupStatus;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferPhoto;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * Kontrakt publicznego odczytu katalogu i kart ofert usług (`/sklep/uslugi*`, `/usluga/{id}-{slug}`).
 * Jedna polityka widoczności: oferta opublikowana, aktywna firma z profilem usługowym, czynna lokalizacja i aktywna kategoria.
 */
class PublicServices
{
    public function __construct(
        private ShopRatings $ratings,
        private Settings $settings,
    ) {}

    /**
     * Drzewo aktywnych kategorii usług (2 poziomy) wraz z liczbami aktywnych ofert.
     *
     * @return array{
     *     tree: list<ServiceCategorySummary>,
     *     totalOffers: int,
     *     bySlug: array<string, ServiceCategorySummary>,
     * }
     */
    public function categoriesWithCounts(): array
    {
        /** @var EloquentCollection<int, ServiceCategory> $categories */
        $categories = ServiceCategory::query()
            ->where('active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $directCounts = $this->visibleBase()
            ->selectRaw('category_id, COUNT(*) as aggregate')
            ->groupBy('category_id')
            ->pluck('aggregate', 'category_id')
            ->all();

        /** @var list<ServiceCategory> $roots */
        $roots = [];
        /** @var array<int, list<ServiceCategory>> $childrenByParent */
        $childrenByParent = [];

        foreach ($categories as $category) {
            if ($category->parent_id === null) {
                $roots[] = $category;
            } else {
                $childrenByParent[$category->parent_id][] = $category;
            }
        }

        $tree = [];
        $bySlug = [];
        $totalOffers = 0;

        foreach ($roots as $root) {
            $childSummaries = [];
            $childrenOfferSum = 0;

            foreach ($childrenByParent[$root->id] ?? [] as $child) {
                $childCount = (int) ($directCounts[$child->id] ?? 0);
                $childrenOfferSum += $childCount;
                $childSummary = $this->toCategorySummary($child, $root->slug, $childCount, []);
                $childSummaries[] = $childSummary;
                $bySlug[$child->slug] = $childSummary;
            }

            $rootCount = (int) ($directCounts[$root->id] ?? 0) + $childrenOfferSum;
            $totalOffers += $rootCount;

            $rootSummary = $this->toCategorySummary($root, null, $rootCount, $childSummaries);
            $tree[] = $rootSummary;
            $bySlug[$root->slug] = $rootSummary;
        }

        return [
            'tree' => $tree,
            'totalOffers' => $totalOffers,
            'bySlug' => $bySlug,
        ];
    }

    /**
     * Jedno wywołanie dla widoku `/sklep/uslugi*`: drzewo kategorii, suma usług oraz opcjonalna aktywna kategoria.
     * Zwraca null, gdy podano nieistniejący lub nieaktywny slug kategorii.
     *
     * @return array{
     *     tree: list<ServiceCategorySummary>,
     *     totalOffers: int,
     *     category: ServiceCategorySummary|null,
     *     parentCategory: ServiceCategorySummary|null,
     * }|null
     */
    public function resolve(?string $categorySlug = null): ?array
    {
        $data = $this->categoriesWithCounts();

        if ($categorySlug === null) {
            return [
                'tree' => $data['tree'],
                'totalOffers' => $data['totalOffers'],
                'category' => null,
                'parentCategory' => null,
            ];
        }

        $category = $data['bySlug'][$categorySlug] ?? null;
        if ($category === null) {
            return null;
        }

        $parentCategory = $category->parentSlug !== null
            ? ($data['bySlug'][$category->parentSlug] ?? null)
            : null;

        return [
            'tree' => $data['tree'],
            'totalOffers' => $data['totalOffers'],
            'category' => $category,
            'parentCategory' => $parentCategory,
        ];
    }

    /**
     * Widoczne oferty i kategorie z niepustą liczbą ofert do mapy witryny (`/sitemap-services.xml`) wraz z podpisem do cache.
     *
     * @return array{
     *     offers: list<array{id: int, slug: string, updatedAt: Carbon|null}>,
     *     categories: list<string>,
     *     lastmod: Carbon|null,
     *     signature: string,
     * }
     */
    public function sitemapData(): array
    {
        $offers = [];
        $lastmod = null;
        foreach ($this->visibleBase()->orderBy('id')->get(['id', 'slug', 'updated_at']) as $offer) {
            $offers[] = ['id' => $offer->id, 'slug' => $offer->slug, 'updatedAt' => $offer->updated_at];
            if (($lastmod === null || $offer->updated_at->gt($lastmod))) {
                $lastmod = $offer->updated_at;
            }
        }

        $categories = [];
        foreach ($this->categoriesWithCounts()['bySlug'] as $slug => $category) {
            if ($category->offerCount > 0) {
                $categories[] = $slug;
            }
        }

        return [
            'offers' => $offers,
            'categories' => $categories,
            'lastmod' => $lastmod,
            'signature' => count($offers).':'.($lastmod?->toAtomString() ?? '').':'.implode(',', $categories),
        ];
    }

    /** Łączna liczba publicznie widocznych ofert usług. */
    public function totalActiveCount(): int
    {
        return $this->visibleBase()->count();
    }

    /**
     * Wyszukuje widoczne oferty usług spełniające kryteria kategorii, okolicy, trybu, ceny i sortowania.
     *
     * @return list<PublicService>
     */
    public function search(?ServiceCategorySummary $category = null, ?ServiceFilter $filter = null): array
    {
        $effectiveFilter = $filter ?? new ServiceFilter;
        $query = $this->visible();

        if ($category !== null) {
            $query->whereIn('category_id', $category->selfAndChildIds());
        }

        if ($effectiveFilter->minPriceGrosze !== null) {
            $query->where('price_from_grosze', '>=', $effectiveFilter->minPriceGrosze);
        }

        if ($effectiveFilter->maxPriceGrosze !== null) {
            $query->where('price_from_grosze', '<=', $effectiveFilter->maxPriceGrosze);
        }

        /** @var EloquentCollection<int, ServiceOffer> $offers */
        $offers = $query->get();
        if ($offers->isEmpty()) {
            return [];
        }

        return $this->filterAndMap($offers, $effectiveFilter);
    }

    /** Stronicowana lista usług dla `/sklep/uslugi` i `/sklep/uslugi/{kategoria}`. */
    public function list(
        ?ServiceCategorySummary $category,
        ServiceFilter $filter,
        int $page = 1,
        ?int $perPage = null,
    ): ServiceListingPage {
        $items = $this->search($category, $filter);
        $perPage = max(1, $perPage ?? $this->defaultPerPage());
        $page = max(1, $page);
        $total = count($items);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);

        return new ServiceListingPage(
            items: $slice,
            total: $total,
            perPage: $perPage,
            currentPage: $page,
            lastPage: $lastPage,
        );
    }

    /**
     * Publicznie widoczne oferty usług wskazanej firmy (np. na wizytówkę firmy).
     *
     * @return list<PublicService>
     */
    public function forShop(int $shopId, ?ServiceFilter $filter = null): array
    {
        $effectiveFilter = $filter ?? new ServiceFilter;
        /** @var EloquentCollection<int, ServiceOffer> $offers */
        $offers = $this->visible()
            ->where('shop_id', $shopId)
            ->get();

        if ($offers->isEmpty()) {
            return [];
        }

        return $this->filterAndMap($offers, $effectiveFilter);
    }

    /** Zwraca aktywną publicznie ofertę usługi po ID lub null. */
    public function findActive(int $id): ?PublicService
    {
        $result = $this->lookup($id);

        return $result->status === ServiceLookupStatus::Active ? $result->service : null;
    }

    /**
     * Rozstrzyga stan oferty usługi dla strony `/usluga/{id}-{slug}`:
     * Active (200/301), Gone (410 dla wycofanej lub nieaktywnej po wcześniejszej publikacji), NotFound (404).
     */
    public function lookup(int $id): ServiceLookupResult
    {
        $offer = ServiceOffer::withoutGlobalScopes()
            ->with(['shop', 'location', 'category.parent', 'photos'])
            ->find($id);

        if ($offer === null) {
            return new ServiceLookupResult(ServiceLookupStatus::NotFound);
        }

        $categoryActive = $offer->category->active
            && ($offer->category->parent_id === null || $offer->category->parent?->active === true);

        $isPubliclyActive = $offer->state === ServiceOfferState::Published
            && $offer->shop->state === ShopState::Active
            && $offer->shop->supportsServices()
            && $offer->location->active
            && $categoryActive;

        if ($isPubliclyActive) {
            $ratings = $this->ratings->forShops([$offer->shop_id]);

            return new ServiceLookupResult(
                status: ServiceLookupStatus::Active,
                service: $this->toDto($offer, $ratings[$offer->shop_id] ?? new ShopRating),
            );
        }

        if ($offer->state === ServiceOfferState::Withdrawn || $offer->published_at !== null) {
            return new ServiceLookupResult(ServiceLookupStatus::Gone);
        }

        return new ServiceLookupResult(ServiceLookupStatus::NotFound);
    }

    /**
     * Podobne aktywne usługi z tej samej kategorii (z wykluczeniem bieżącej oferty).
     *
     * @return list<PublicService>
     */
    public function similar(PublicService $service, ?int $limit = null): array
    {
        $max = max(1, $limit ?? $this->defaultSimilarLimit());

        /** @var EloquentCollection<int, ServiceOffer> $offers */
        $offers = $this->visible()
            ->where('category_id', $service->categoryId)
            ->where('id', '!=', $service->id)
            ->get();

        if ($offers->isEmpty()) {
            return [];
        }

        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $cityKey = OfferAvailability::cityKey($service->locationCity);

        $list = [];
        foreach ($offers as $offer) {
            $distance = null;
            if (
                $cityKey !== null
                && OfferAvailability::cityKey($offer->location->city) === $cityKey
            ) {
                $distance = 0.0;
            } elseif (
                $service->locationLatitude !== null
                && $service->locationLongitude !== null
                && $offer->location->latitude !== null
                && $offer->location->longitude !== null
            ) {
                $distance = GeoDistance::roundedKm(
                    $service->locationLatitude,
                    $service->locationLongitude,
                    $offer->location->latitude,
                    $offer->location->longitude,
                    1,
                );
            }

            $list[] = $this->toDto($offer, $ratings[$offer->shop_id] ?? new ShopRating, $distance);
        }

        usort($list, fn (PublicService $a, PublicService $b): int => $this->compareServices($a, $b, OfferSort::Relevance));

        return array_slice($list, 0, $max);
    }

    /**
     * Alfabetyczna lista miast aktywnych baz usługodawców oraz miejscowości w zasięgu ich dojazdu.
     *
     * @return list<string>
     */
    public function activeCities(): array
    {
        /** @var EloquentCollection<int, ServiceOffer> $offers */
        $offers = $this->visibleBase()
            ->with('location')
            ->get(['id', 'location_id', 'service_mode', 'service_radius_km']);

        if ($offers->isEmpty()) {
            return [];
        }

        $byKey = [];
        /** @var list<array{lat: float, lon: float, radius: int}> $onsiteZones */
        $onsiteZones = [];

        foreach ($offers as $offer) {
            $location = $offer->location;
            $trimmed = trim($location->city);
            $key = OfferAvailability::cityKey($trimmed);
            if ($key !== null && ! isset($byKey[$key])) {
                $byKey[$key] = $trimmed;
            }

            if (
                $offer->service_mode->includesOnsite()
                && $offer->service_radius_km !== null
                && $offer->service_radius_km > 0
                && $location->latitude !== null
                && $location->longitude !== null
            ) {
                $onsiteZones[] = [
                    'lat' => $location->latitude,
                    'lon' => $location->longitude,
                    'radius' => $offer->service_radius_km,
                ];
            }
        }

        if ($onsiteZones !== []) {
            foreach (DeliveryLocality::query()->orderBy('name')->get() as $locality) {
                $trimmed = trim($locality->name);
                $key = OfferAvailability::cityKey($trimmed);
                if ($key === null || isset($byKey[$key])) {
                    continue;
                }

                foreach ($onsiteZones as $zone) {
                    $distance = GeoDistance::roundedKm(
                        $zone['lat'],
                        $zone['lon'],
                        $locality->latitude,
                        $locality->longitude,
                        1,
                    );
                    if ($distance <= (float) $zone['radius']) {
                        $byKey[$key] = $trimmed;
                        break;
                    }
                }
            }
        }

        ksort($byKey, SORT_STRING);

        return array_values($byKey);
    }

    public function defaultPerPage(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['shop_per_page'] ?? 12));
    }

    public function defaultSimilarLimit(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['similar_limit'] ?? 4));
    }

    /** @return Builder<ServiceOffer> */
    private function visibleBase(): Builder
    {
        return ServiceOffer::query()
            ->where('state', ServiceOfferState::Published->value)
            ->whereHas('shop', fn ($q) => $q
                ->where('state', ShopState::Active->value)
                ->whereIn('profile_type', [
                    ShopProfile::ServiceProvider->value,
                    ShopProfile::Both->value,
                ]))
            ->whereHas('location', fn ($q) => $q->where('active', true))
            ->whereHas('category', fn ($q) => $q
                ->where('active', true)
                ->where(fn ($parent) => $parent
                    ->whereNull('parent_id')
                    ->orWhereHas('parent', fn ($p) => $p->where('active', true))));
    }

    /** @return Builder<ServiceOffer> */
    private function visible(): Builder
    {
        return $this->visibleBase()
            ->with(['shop', 'location', 'category.parent', 'photos'])
            ->orderBy('id');
    }

    /**
     * @param  EloquentCollection<int, ServiceOffer>  $offers
     * @return list<PublicService>
     */
    private function filterAndMap(EloquentCollection $offers, ServiceFilter $filter): array
    {
        $cityKey = OfferAvailability::cityKey($filter->city);
        $localities = $cityKey !== null ? OfferAvailability::localitiesForCityKey($cityKey) : [];
        $useCoordSearch = $filter->hasCoordinates() && ($cityKey === null || $filter->radiusKm !== null);
        $coordDistances = $useCoordSearch
            ? $this->locationDistances((float) $filter->latitude, (float) $filter->longitude, $filter->radiusKm)
            : [];

        /** @var list<array{offer: ServiceOffer, distanceKm: float|null}> $matched */
        $matched = [];
        foreach ($offers as $offer) {
            if ($filter->mode !== null) {
                $modeMatches = match ($filter->mode) {
                    ServiceMode::Stationary => $offer->service_mode->includesStationary(),
                    ServiceMode::Onsite => $offer->service_mode->includesOnsite(),
                    ServiceMode::Both => $offer->service_mode === ServiceMode::Both,
                };
                if (! $modeMatches) {
                    continue;
                }
            }

            if ($filter->minPriceGrosze !== null && $offer->price_from_grosze < $filter->minPriceGrosze) {
                continue;
            }
            if ($filter->maxPriceGrosze !== null && $offer->price_from_grosze > $filter->maxPriceGrosze) {
                continue;
            }

            $distanceKm = null;
            if ($useCoordSearch) {
                $location = $offer->location;
                if ($location->latitude !== null && $location->longitude !== null) {
                    if (! isset($coordDistances[$offer->location_id])) {
                        continue;
                    }
                    $distanceKm = $coordDistances[$offer->location_id];
                    if ($offer->service_mode === ServiceMode::Onsite) {
                        if ($offer->service_radius_km === null || $offer->service_radius_km <= 0 || $distanceKm > (float) $offer->service_radius_km) {
                            continue;
                        }
                    }
                } elseif ($cityKey === null || OfferAvailability::cityKey($location->city) !== $cityKey) {
                    continue;
                }
            } elseif ($cityKey !== null) {
                $areaMatch = $this->matchArea($offer, $cityKey, $localities, $filter->radiusKm);
                if (! $areaMatch['matched']) {
                    continue;
                }
                $distanceKm = $areaMatch['distanceKm'];
            }

            $matched[] = [
                'offer' => $offer,
                'distanceKm' => $distanceKm,
            ];
        }

        if ($matched === []) {
            return [];
        }

        $shopIds = array_values(array_unique(array_map(
            static fn (array $row): int => $row['offer']->shop_id,
            $matched,
        )));
        $ratings = $this->ratings->forShops($shopIds);

        $list = [];
        foreach ($matched as $row) {
            $offer = $row['offer'];
            $list[] = $this->toDto($offer, $ratings[$offer->shop_id] ?? new ShopRating, $row['distanceKm']);
        }

        usort($list, fn (PublicService $a, PublicService $b): int => $this->compareServices($a, $b, $filter->sort));

        return $list;
    }

    /**
     * @param  list<DeliveryLocality>  $localities
     * @return array{matched: bool, distanceKm: float|null}
     */
    private function matchArea(ServiceOffer $offer, string $cityKey, array $localities, ?int $maxRadiusKm): array
    {
        $location = $offer->location;
        if (OfferAvailability::cityKey($location->city) === $cityKey) {
            return ['matched' => true, 'distanceKm' => 0.0];
        }

        if ($location->latitude === null || $location->longitude === null || $localities === []) {
            return ['matched' => false, 'distanceKm' => null];
        }

        $distances = [];
        foreach ($localities as $locality) {
            $distances[] = GeoDistance::roundedKm(
                $location->latitude,
                $location->longitude,
                $locality->latitude,
                $locality->longitude,
                1,
            );
        }

        $minDistance = min($distances);

        if ($maxRadiusKm !== null && $maxRadiusKm > 0) {
            if ($minDistance > (float) $maxRadiusKm) {
                return ['matched' => false, 'distanceKm' => $minDistance];
            }

            if ($offer->service_mode === ServiceMode::Onsite) {
                $ok = $offer->service_radius_km !== null
                    && $offer->service_radius_km > 0
                    && $minDistance <= (float) $offer->service_radius_km;

                return ['matched' => $ok, 'distanceKm' => $minDistance];
            }

            return ['matched' => true, 'distanceKm' => $minDistance];
        }

        if (! $offer->service_mode->includesOnsite() || $offer->service_radius_km === null || $offer->service_radius_km <= 0) {
            return ['matched' => false, 'distanceKm' => $minDistance];
        }

        return [
            'matched' => $minDistance <= (float) $offer->service_radius_km,
            'distanceKm' => $minDistance,
        ];
    }

    private function toDto(ServiceOffer $offer, ShopRating $rating, ?float $distanceKm = null): PublicService
    {
        $approvedPhotos = [];
        foreach ($offer->photos as $photo) {
            if ($photo->verification_state !== ServicePhotoVerificationState::Approved) {
                continue;
            }
            $url = self::publicPhotoUrl($photo);
            if ($url === null) {
                continue;
            }
            $approvedPhotos[] = new PublicServicePhoto(
                id: $photo->id,
                url: $url,
                altText: filled($photo->alt_text) ? trim((string) $photo->alt_text) : $offer->title,
                sortOrder: $photo->sort_order,
            );
        }

        $hideStreet = $offer->location->hide_street_address;
        $locationAddress = $hideStreet ? null : (filled($offer->location->address) ? trim($offer->location->address) : null);

        $shopAddress = filled($offer->shop->address)
            ? trim((string) $offer->shop->address)
            : ($hideStreet
                ? (filled($offer->location->city) ? trim($offer->location->city) : null)
                : (trim($offer->location->address.($offer->location->city !== '' ? ', '.$offer->location->city : ''), ', ') ?: null));

        return new PublicService(
            id: $offer->id,
            title: $offer->title,
            slug: $offer->slug,
            description: $offer->description,
            categoryId: $offer->category->id,
            categorySlug: $offer->category->slug,
            categoryName: $offer->category->name,
            parentCategoryId: $offer->category->parent?->id,
            parentCategorySlug: $offer->category->parent?->slug,
            parentCategoryName: $offer->category->parent?->name,
            priceFromGrosze: $offer->price_from_grosze,
            priceToGrosze: $offer->price_to_grosze,
            priceUnit: $offer->price_unit,
            serviceMode: $offer->service_mode,
            serviceRadiusKm: $offer->service_radius_km,
            travelFeeGrosze: $offer->travel_fee_grosze,
            leadTimeLabel: $offer->lead_time_label,
            shopId: $offer->shop_id,
            shopName: $offer->shop->name,
            shopSlug: $offer->shop->slug,
            shopNip: $offer->shop->nip,
            shopAddress: $shopAddress,
            shopContactEmail: $offer->shop->contact_email,
            shopContactPhone: $offer->shop->contact_phone,
            shopRatingAvg: $rating->average,
            shopRatingCount: $rating->count,
            locationId: $offer->location_id,
            locationName: $offer->location->name,
            locationCity: $offer->location->city,
            locationAddress: $locationAddress,
            hideStreetAddress: $hideStreet,
            locationPhone: $offer->location->phone,
            locationOpeningHours: $offer->location->opening_hours,
            locationLatitude: $offer->location->latitude,
            locationLongitude: $offer->location->longitude,
            thumbnailUrl: $approvedPhotos[0]->url ?? null,
            photos: $approvedPhotos,
            publishedAt: $offer->published_at,
            createdAt: $offer->created_at,
            distanceKm: $distanceKm,
        );
    }

    /** @param list<ServiceCategorySummary> $children */
    private function toCategorySummary(
        ServiceCategory $category,
        ?string $parentSlug,
        int $offerCount,
        array $children,
    ): ServiceCategorySummary {
        return new ServiceCategorySummary(
            id: $category->id,
            parentId: $category->parent_id,
            slug: $category->slug,
            parentSlug: $parentSlug,
            name: $category->name,
            intro: $category->intro,
            description: $category->description,
            seoTitle: $category->seo_title,
            seoDescription: $category->seo_description,
            sortOrder: $category->sort_order,
            offerCount: $offerCount,
            children: $children,
        );
    }

    /**
     * @return array<int, float> mapa location_id => odległość w km (MySQL ST_Distance_Sphere)
     */
    private function locationDistances(float $lat, float $lng, ?int $radiusKm = null): array
    {
        $query = Location::query()
            ->where('active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->select('id')
            ->selectRaw(
                'ST_Distance_Sphere(POINT(IF(longitude = -180, 180, longitude), latitude), POINT(?, ?)) / 1000 AS distance',
                [$lng === -180.0 ? 180.0 : $lng, $lat],
            );

        if ($radiusKm !== null && $radiusKm > 0) {
            $query->having('distance', '<=', $radiusKm);
        }

        $rows = $query->orderBy('distance')->get();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->id] = (float) $row->getAttribute('distance');
        }

        return $result;
    }

    private function compareServices(PublicService $a, PublicService $b, OfferSort $sort): int
    {
        return match ($sort) {
            OfferSort::Relevance, OfferSort::Nearest => [
                $a->distanceKm ?? 999999.0,
                $a->priceFromGrosze,
                $a->id,
            ] <=> [
                $b->distanceKm ?? 999999.0,
                $b->priceFromGrosze,
                $b->id,
            ],
            OfferSort::PriceAsc => [$a->priceFromGrosze, $a->id] <=> [$b->priceFromGrosze, $b->id],
            OfferSort::PriceDesc => [$b->priceFromGrosze, $b->id] <=> [$a->priceFromGrosze, $a->id],
            OfferSort::Newest => [
                ($b->publishedAt ?? $b->createdAt)->getTimestamp(),
                $b->id,
            ] <=> [
                ($a->publishedAt ?? $a->createdAt)->getTimestamp(),
                $a->id,
            ],
        };
    }

    private static function publicPhotoUrl(ServiceOfferPhoto $photo): ?string
    {
        $path = trim($photo->path);
        if ($path === '') {
            return null;
        }

        if (str_starts_with($path, '/') || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return '/storage/'.ltrim($path, '/');
    }
}
