<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\Campaigns\Data\CampaignSummary;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Data\OfferFilter;
use App\Domain\Shops\Data\OfferLookupResult;
use App\Domain\Shops\Data\OfferLookupStatus;
use App\Domain\Shops\Data\OfferSort;
use App\Domain\Shops\Data\PromotedOfferCard;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\PublicShopLocation;
use App\Domain\Shops\Data\PublicShopShippingMethod;
use App\Domain\Shops\Data\ShopRating;
use App\Domain\Shops\EffectivePrice;
use App\Domain\Shops\GeoDistance;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\LocalDelivery;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\OfferAvailability;
use App\Domain\Shops\PriceHistory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * Odczyt widocznych ofert dla innych modułów (doradca, koszyk, promocje). Jedna polityka kwalifikacji: oferta opublikowana,
 * w oknie ważności `[od, do)`, sklep aktywny, placówka czynna, rekord katalogu aktywny. Ilość 0 jest zwracana (niedostępna).
 */
class PublicOffers
{
    public function __construct(
        private Catalog $catalog,
        private ShopRatings $ratings,
        private PriceHistory $history,
        private ?Campaigns $campaigns = null,
        private ?InStockEligibility $inStock = null,
    ) {}

    /** @return array{lat: float, lng: float, label: string}|null */
    public function cityLocation(string $city): ?array
    {
        $cityKey = OfferAvailability::cityKey($city);
        if ($cityKey === null) {
            return null;
        }

        $locations = Location::query()
            ->where('active', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereHas('shop', fn ($q) => $q->where('state', ShopState::Active->value))
            ->get(['city', 'latitude', 'longitude'])
            ->filter(static fn (Location $location): bool => OfferAvailability::cityKey($location->city) === $cityKey)
            ->values();

        if ($locations->isNotEmpty()) {
            /** @var Location $first */
            $first = $locations->first();

            return [
                'lat' => (float) $locations->avg('latitude'),
                'lng' => (float) $locations->avg('longitude'),
                'label' => trim($first->city) !== '' ? trim($first->city) : trim($city),
            ];
        }

        $localities = OfferAvailability::localitiesForCityKey($cityKey);
        if ($localities !== []) {
            $count = count($localities);
            $latSum = 0.0;
            $lngSum = 0.0;
            foreach ($localities as $locality) {
                $latSum += $locality->latitude;
                $lngSum += $locality->longitude;
            }

            return [
                'lat' => $latSum / $count,
                'lng' => $lngSum / $count,
                'label' => trim($localities[0]->name) !== '' ? trim($localities[0]->name) : trim($city),
            ];
        }

        return null;
    }

    /**
     * Odległości (km) czynnych placówek ze współrzędnymi od punktu (lat, lng) wyliczone przez MySQL ST_Distance_Sphere.
     *
     * @return array<int, float> mapa location_id => odległość w km
     */
    public function locationDistances(float $lat, float $lng, ?int $radiusKm = null): array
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

    /** @return list<array{offer: PublicOffer, distance: float}> */
    public function nearbyPickup(float $lat, float $lng, int $radiusKm, int $limit): array
    {
        if ($limit <= 0 || $radiusKm <= 0) {
            return [];
        }

        $distances = $this->locationDistances($lat, $lng, $radiusKm);
        if ($distances === []) {
            return [];
        }

        $ids = $this->visible()->whereIn('location_id', array_keys($distances))->pluck('id')->all();
        $offers = $this->forOffers($ids);
        $result = [];
        foreach ($offers as $offer) {
            $result[] = ['offer' => $offer, 'distance' => (float) $distances[$offer->locationId]];
        }
        usort($result, fn ($a, $b) => [$a['distance'], $a['offer']->id] <=> [$b['distance'], $b['offer']->id]);

        return array_slice($result, 0, $limit);
    }

    /**
     * @param  list<string>  $legacyIds
     * @return array<string, list<PublicOffer>> po `legacy_id`; rekordy bez ofert są pominięte; domyślnie najpierw oferty „Na stanie”, potem od najtańszej (wg ceny efektywnej)
     */
    public function forRecords(Area $area, array $legacyIds, ?string $city = null, ?OfferFilter $filter = null): array
    {
        if ($legacyIds === []) {
            return [];
        }

        if ($filter !== null && $filter->area !== null && $filter->area !== $area) {
            return [];
        }

        $present = $this->catalog->labels($area, $legacyIds);
        $offers = $this->visible()->where('area', $area->value)->whereIn('legacy_id', array_keys($present))->get();

        ['offers' => $offers, 'distances' => $distances] = $this->applyLocationFilter($offers, $filter, $city);

        if ($offers->isEmpty()) {
            return [];
        }

        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $refs = $this->history->references($offers->filter(fn (Offer $o) => EffectivePrice::promoActive($o)));
        $activeCampaigns = $this->activeCampaignsFor($offers);
        $inStock = $this->inStockEligibility()->forOffers($offers, assumeCatalogActive: true);
        $sort = $filter->sort ?? OfferSort::Relevance;

        $result = [];
        foreach ($offers as $o) {
            $dto = $this->dto(
                $o,
                $ratings[$o->shop_id],
                $refs[$o->id] ?? null,
                $activeCampaigns,
                $inStock[$o->id] ?? false,
                $distances[$o->location_id] ?? null,
            );
            if ($filter !== null && ! $filter->matchesOfferAttributes($dto)) {
                continue;
            }
            $result[$o->legacy_id][] = $dto;
        }
        foreach ($result as &$list) {
            $list = $this->sortOffers($list, $sort);
        }

        return $result;
    }

    /**
     * Wyszukuje wszystkie widoczne oferty spełniające kryteria filtra i sortowania.
     *
     * @return list<PublicOffer>
     */
    public function search(OfferFilter $filter): array
    {
        $query = $this->visible();
        if ($filter->shopId !== null) {
            $query->where('shop_id', $filter->shopId);
        }
        if ($filter->area !== null) {
            $query->where('area', $filter->area->value);
        }
        if ($filter->inStockOnly) {
            $query->where('free_qty', '>', 0);
        }
        if ($filter->deliveryOnly) {
            $query->whereHas('location', fn ($lq) => $lq
                ->where('delivery_enabled', true)
                ->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->where('delivery_radius_km', '>', 0));
        }
        if ($filter->shippingOnly) {
            $query->where('shippable', true)
                ->where('area', '!=', Area::Fauna->value)
                ->whereHas('location.activeShippingMethods');
        }

        $offers = $query->get();

        ['offers' => $offers, 'distances' => $distances] = $this->applyLocationFilter($offers, $filter);

        if ($offers->isEmpty()) {
            return [];
        }

        $present = [];
        foreach ($offers->groupBy(fn (Offer $o): string => $o->area->value) as $areaValue => $group) {
            $present[$areaValue] = $this->catalog->labels(Area::from($areaValue), $group->pluck('legacy_id')->unique()->values()->all());
        }

        $offers = $offers->filter(fn (Offer $o): bool => isset($present[$o->area->value][$o->legacy_id]))->values();
        if ($offers->isEmpty()) {
            return [];
        }

        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $refs = $this->history->references($offers->filter(fn (Offer $o) => EffectivePrice::promoActive($o)));
        $activeCampaigns = $this->activeCampaignsFor($offers);
        $inStock = $this->inStockEligibility()->forOffers($offers, assumeCatalogActive: true);

        $list = [];
        foreach ($offers as $o) {
            $dto = $this->dto(
                $o,
                $ratings[$o->shop_id],
                $refs[$o->id] ?? null,
                $activeCampaigns,
                $inStock[$o->id] ?? false,
                $distances[$o->location_id] ?? null,
            );
            if ($filter->matchesOfferAttributes($dto)) {
                $list[] = $dto;
            }
        }

        return $this->sortOffers($list, $filter->sort);
    }

    /**
     * Filtruje i sortuje pobraną już listę ofert według podanego filtra.
     *
     * @param  list<PublicOffer>  $offers
     * @return list<PublicOffer>
     */
    public function filterOffers(array $offers, OfferFilter $filter): array
    {
        if ($offers === []) {
            return [];
        }

        $cityKey = OfferAvailability::cityKey($filter->city);
        $localities = $cityKey !== null ? OfferAvailability::localitiesForCityKey($cityKey) : [];
        $distances = $filter->hasCoordinates()
            ? $this->locationDistances((float) $filter->latitude, (float) $filter->longitude, $filter->radiusKm)
            : [];

        $filtered = [];
        foreach ($offers as $offer) {
            if ($filter->hasCoordinates()) {
                if ($offer->locationLatitude !== null && $offer->locationLongitude !== null) {
                    $inRadius = isset($distances[$offer->locationId]);
                    $inDelivery = $cityKey !== null && $offer->offersDelivery() && OfferAvailability::matchesOfferCity($offer, $cityKey, $localities);
                    if (! $inRadius && ! $inDelivery) {
                        continue;
                    }
                } elseif ($cityKey === null || OfferAvailability::cityKey($offer->locationCity) !== $cityKey) {
                    continue;
                }
            } elseif ($cityKey !== null && ! OfferAvailability::matchesOfferCity($offer, $cityKey, $localities)) {
                continue;
            }
            if (! $filter->matchesOfferAttributes($offer)) {
                continue;
            }
            $filtered[] = $offer;
        }

        return $this->sortOffers($filtered, $filter->sort);
    }

    /**
     * Publicznie widoczne oferty o dokładnym kodzie EAN (aktywny sklep, czynna placówka, opublikowana w oknie ważności,
     * aktywny rekord katalogu). Nie odczytuje prywatnych pozycji kartoteki `shop_stock_items`.
     *
     * @return list<PublicOffer>
     */
    public function forEan(string $ean, ?string $city = null, ?OfferFilter $filter = null): array
    {
        $code = trim($ean);
        if ($code === '') {
            return [];
        }

        $offers = $this->visible()->where('ean', $code)->get();

        ['offers' => $offers, 'distances' => $distances] = $this->applyLocationFilter($offers, $filter, $city);

        if ($offers->isEmpty()) {
            return [];
        }

        $present = [];
        foreach ($offers->groupBy(fn (Offer $o): string => $o->area->value) as $areaValue => $group) {
            $present[$areaValue] = $this->catalog->labels(Area::from($areaValue), $group->pluck('legacy_id')->unique()->values()->all());
        }

        $offers = $offers->filter(fn (Offer $o): bool => isset($present[$o->area->value][$o->legacy_id]))->values();
        if ($offers->isEmpty()) {
            return [];
        }

        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $refs = $this->history->references($offers->filter(fn (Offer $o) => EffectivePrice::promoActive($o)));
        $activeCampaigns = $this->activeCampaignsFor($offers);
        $inStock = $this->inStockEligibility()->forOffers($offers, assumeCatalogActive: true);

        $list = $offers->map(fn (Offer $o): PublicOffer => $this->dto(
            $o,
            $ratings[$o->shop_id],
            $refs[$o->id] ?? null,
            $activeCampaigns,
            $inStock[$o->id] ?? false,
            $distances[$o->location_id] ?? null,
        ))->values()->all();

        usort($list, fn (PublicOffer $a, PublicOffer $b): int => [! $a->inStock, $a->priceGrosze, $a->id] <=> [! $b->inStock, $b->priceGrosze, $b->id]);

        return $list;
    }

    /**
     * Widoczne oferty po identyfikatorach (koszyk): ta sama polityka kwalifikacji co w `forRecords`.
     *
     * @param  list<int>  $ids
     * @return array<int, PublicOffer> po id oferty; niewidoczne pominięte
     */
    public function forOffers(array $ids): array
    {
        $offers = $this->visible()->whereIn('id', $ids)->get();
        $present = [];
        foreach ($offers->groupBy(fn (Offer $o) => $o->area->value) as $area => $group) {
            $present[$area] = $this->catalog->labels(Area::from($area), $group->pluck('legacy_id')->all());
        }

        $offers = $offers->filter(fn (Offer $o) => isset($present[$o->area->value][$o->legacy_id]));
        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $refs = $this->history->references($offers->filter(fn (Offer $o) => EffectivePrice::promoActive($o)));
        $activeCampaigns = $this->activeCampaignsFor($offers);
        $inStock = $this->inStockEligibility()->forOffers($offers, assumeCatalogActive: true);

        return $offers->mapWithKeys(fn (Offer $o) => [$o->id => $this->dto($o, $ratings[$o->shop_id], $refs[$o->id] ?? null, $activeCampaigns, $inStock[$o->id] ?? false)])->all();
    }

    /**
     * Rozstrzyga stan pojedynczej oferty dla karty `/oferta/{id}-{slug}`:
     * Active (200/301), Gone (410 dla wygasłej, wycofanej lub wstrzymanej), NotFound (404 dla nieistniejącej lub szkicu).
     */
    public function lookup(int $id): OfferLookupResult
    {
        $offer = Offer::withoutGlobalScopes()
            ->with(['shop', 'location.activeShippingMethods'])
            ->find($id);

        if ($offer === null) {
            return new OfferLookupResult(OfferLookupStatus::NotFound);
        }

        $now = now();
        $recordName = $this->catalog->labels($offer->area, [$offer->legacy_id])[$offer->legacy_id] ?? null;

        $isPubliclyActive = $offer->state === OfferState::Published
            && $offer->valid_from <= $now
            && $offer->valid_to > $now
            && $offer->shop->state === ShopState::Active
            && $offer->location->active
            && $offer->isEligibleForPublicListing()
            && $recordName !== null;

        if ($isPubliclyActive) {
            $collection = $offer->newCollection([$offer]);
            $ratings = $this->ratings->forShops([$offer->shop_id]);
            $refs = $this->history->references($collection->filter(fn (Offer $o): bool => EffectivePrice::promoActive($o)));
            $activeCampaigns = $this->activeCampaignsFor($collection);
            $inStock = $this->inStockEligibility()->forOffers($collection, assumeCatalogActive: true);

            return new OfferLookupResult(
                status: OfferLookupStatus::Active,
                offer: $this->dto(
                    $offer,
                    $ratings[$offer->shop_id],
                    $refs[$offer->id] ?? null,
                    $activeCampaigns,
                    $inStock[$offer->id] ?? false,
                ),
                area: $offer->area,
                legacyId: $offer->legacy_id,
                recordName: $recordName,
                slug: PublicOffer::slugFor($recordName),
                location: $this->locationDto($offer->location),
            );
        }

        $isGone = in_array($offer->state, [OfferState::Expired, OfferState::Withdrawn], true)
            || (
                $offer->state === OfferState::Published
                && $offer->valid_from <= $now
                && (
                    $offer->valid_to <= $now
                    || in_array($offer->shop->state, [ShopState::Suspended, ShopState::Ended], true)
                    || ! $offer->location->active
                    || $recordName === null
                )
            );

        if ($isGone) {
            return new OfferLookupResult(
                status: OfferLookupStatus::Gone,
                area: $offer->area,
                legacyId: $offer->legacy_id,
                recordName: $recordName,
            );
        }

        return new OfferLookupResult(OfferLookupStatus::NotFound);
    }

    /**
     * Aktywne publicznie oferty do podmapy `/sitemap-offers.xml` wraz z podpisem do cache i lastmod.
     *
     * @return array{
     *     offers: list<array{id: int, slug: string, updatedAt: Carbon|null}>,
     *     lastmod: Carbon|null,
     *     signature: string,
     * }
     */
    public function sitemapData(): array
    {
        $offers = Offer::query()
            ->where('state', OfferState::Published->value)
            ->where('valid_from', '<=', now())
            ->where('valid_to', '>', now())
            ->whereHas('shop', fn ($q) => $q->where('state', ShopState::Active->value))
            ->whereHas('location', fn ($q) => $q->where('active', true))
            ->eligibleForPublicListing()
            ->orderBy('id')
            ->get(['id', 'area', 'legacy_id', 'updated_at']);

        if ($offers->isEmpty()) {
            return ['offers' => [], 'lastmod' => null, 'signature' => '0:'];
        }

        $fieldMap = $this->catalog->categoryFieldMap();
        /** @var list<array{id: int, slug: string, updatedAt: Carbon|null}> $rows */
        $rows = [];
        /** @var list<string> $sigParts */
        $sigParts = [];
        $lastmod = null;

        foreach ($offers as $offer) {
            $entry = $fieldMap[$offer->area->value.':'.$offer->legacy_id] ?? null;
            if ($entry === null) {
                continue;
            }

            $slug = PublicOffer::slugFor($entry['name']);
            $updatedAt = $offer->updated_at;
            if ($updatedAt !== null && ($lastmod === null || $updatedAt->gt($lastmod))) {
                $lastmod = $updatedAt;
            }

            $rows[] = [
                'id' => $offer->id,
                'slug' => $slug,
                'updatedAt' => $updatedAt,
            ];
            $sigParts[] = $offer->id.':'.$slug.':'.($updatedAt?->getTimestamp() ?? 0);
        }

        if ($rows === []) {
            return ['offers' => [], 'lastmod' => null, 'signature' => '0:'];
        }

        return [
            'offers' => $rows,
            'lastmod' => $lastmod,
            'signature' => count($rows).':'.substr(hash('xxh3', implode('|', $sigParts)), 0, 12),
        ];
    }

    /**
     * Widoczne, dostępne oferty wskazanej placówki, opcjonalnie w przedziale ceny efektywnej,
     * z wykluczeniem podanych identyfikatorów ofert. Najpierw „Na stanie”, potem promocje, potem cena rosnąco.
     *
     * @param  list<int>  $excludeOfferIds
     * @return list<PublicOffer>
     */
    public function forShopLocationInPriceRange(
        int $shopId,
        int $locationId,
        ?int $minPriceGrosze = null,
        ?int $maxPriceGrosze = null,
        array $excludeOfferIds = [],
        int $limit = 6,
        bool $shippableOnly = false,
    ): array {
        if ($limit <= 0) {
            return [];
        }
        if ($minPriceGrosze !== null && $maxPriceGrosze !== null && $maxPriceGrosze < $minPriceGrosze) {
            return [];
        }

        $query = $this->visible()
            ->where('shop_id', $shopId)
            ->where('location_id', $locationId)
            ->where('free_qty', '>', 0);

        if ($shippableOnly) {
            $query->where('shippable', true)
                ->where('area', '!=', Area::Fauna->value);
        }

        $excluded = array_values(array_unique(array_map('intval', $excludeOfferIds)));
        if ($excluded !== []) {
            $query->whereNotIn('id', $excluded);
        }

        $offers = $query->get();
        if ($offers->isEmpty()) {
            return [];
        }

        if ($minPriceGrosze !== null || $maxPriceGrosze !== null) {
            $offers = $offers->filter(static function (Offer $o) use ($minPriceGrosze, $maxPriceGrosze): bool {
                $price = EffectivePrice::of($o);
                if ($minPriceGrosze !== null && $price < $minPriceGrosze) {
                    return false;
                }
                if ($maxPriceGrosze !== null && $price > $maxPriceGrosze) {
                    return false;
                }

                return true;
            })->values();
        }

        if ($offers->isEmpty()) {
            return [];
        }

        $present = [];
        foreach ($offers->groupBy(fn (Offer $o): string => $o->area->value) as $areaValue => $group) {
            $present[$areaValue] = $this->catalog->labels(Area::from($areaValue), $group->pluck('legacy_id')->unique()->values()->all());
        }

        $offers = $offers->filter(fn (Offer $o): bool => isset($present[$o->area->value][$o->legacy_id]))->values();
        if ($offers->isEmpty()) {
            return [];
        }

        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $refs = $this->history->references($offers->filter(fn (Offer $o): bool => EffectivePrice::promoActive($o)));
        $activeCampaigns = $this->activeCampaignsFor($offers);
        $inStock = $this->inStockEligibility()->forOffers($offers, assumeCatalogActive: true);

        $list = $offers->map(fn (Offer $o): PublicOffer => $this->dto(
            $o,
            $ratings[$o->shop_id],
            $refs[$o->id] ?? null,
            $activeCampaigns,
            $inStock[$o->id] ?? false,
        ))->values()->all();

        usort($list, static function (PublicOffer $a, PublicOffer $b): int {
            $promoA = $a->promoEndsAt !== null || ($a->regularPriceGrosze !== null && $a->priceGrosze < $a->regularPriceGrosze);
            $promoB = $b->promoEndsAt !== null || ($b->regularPriceGrosze !== null && $b->priceGrosze < $b->regularPriceGrosze);

            return [! $a->inStock, ! $promoA, $a->priceGrosze, $a->id]
                <=> [! $b->inStock, ! $promoB, $b->priceGrosze, $b->id];
        });

        return array_slice($list, 0, $limit);
    }

    /**
     * Widoczne, dostępne oferty z aktywną promocją i wyznaczalną ceną odniesienia (historia cen przed startem promocji).
     * Domyślne sortowanie: najpierw „Na stanie”, potem rosnąco po cenie efektywnej, następnie po id oferty.
     *
     * @return list<PromotedOfferCard>
     */
    public function promoted(?string $city, ?int $campaignId = null, ?Area $area = null, ?OfferFilter $filter = null): array
    {
        if ($campaignId !== null && $this->campaignsContract()->activeByIds([$campaignId]) === []) {
            return [];
        }

        $effectiveCity = $filter !== null ? $filter->city : $city;
        $effectiveArea = $filter !== null ? $filter->area : $area;

        $now = now();
        $query = $this->visible()
            ->where('free_qty', '>', 0)
            ->whereNotNull('promo_price_grosze')
            ->whereNotNull('promo_from')
            ->whereNotNull('promo_to')
            ->where('promo_from', '<=', $now)
            ->where('promo_to', '>', $now);

        if ($campaignId !== null) {
            $query->where('campaign_id', $campaignId);
        }
        if ($effectiveArea !== null) {
            $query->where('area', $effectiveArea->value);
        }

        $offers = $query->get();

        ['offers' => $offers, 'distances' => $distances] = $this->applyLocationFilter($offers, $filter, $effectiveCity);

        if ($offers->isEmpty()) {
            return [];
        }

        $present = [];
        foreach ($offers->groupBy(fn (Offer $o): string => $o->area->value) as $areaValue => $group) {
            $areaEnum = Area::from($areaValue);
            $ids = $group->pluck('legacy_id')->unique()->values()->all();
            $present[$areaValue] = $this->catalog->labels($areaEnum, $ids);
        }

        $offers = $offers->filter(fn (Offer $o): bool => isset($present[$o->area->value][$o->legacy_id]));
        if ($offers->isEmpty()) {
            return [];
        }

        $refs = $this->history->references($offers);
        $offers = $offers->filter(fn (Offer $o): bool => isset($refs[$o->id]));
        if ($offers->isEmpty()) {
            return [];
        }

        $thumbnails = $this->catalog->offerThumbnails(
            $offers->map(static fn (Offer $o): array => [
                'area' => $o->area,
                'legacy_id' => $o->legacy_id,
                'shop_id' => $o->shop_id,
            ])->values()->all(),
        );

        $ratings = $this->ratings->forShops($offers->pluck('shop_id')->unique()->values()->all());
        $activeCampaigns = $this->activeCampaignsFor($offers);
        $inStock = $this->inStockEligibility()->forOffers($offers, assumeCatalogActive: true);

        $cards = [];
        foreach ($offers as $o) {
            $dto = $this->dto(
                $o,
                $ratings[$o->shop_id],
                $refs[$o->id],
                $activeCampaigns,
                $inStock[$o->id] ?? false,
                $distances[$o->location_id] ?? null,
            );
            if ($filter !== null && ! $filter->matchesOfferAttributes($dto)) {
                continue;
            }
            $thumb = $thumbnails[$o->area->value.':'.$o->legacy_id.':'.$o->shop_id] ?? null;
            $cards[] = new PromotedOfferCard(
                offer: $dto,
                recordName: $present[$o->area->value][$o->legacy_id],
                area: $o->area,
                thumbnailUrl: $thumb['url'] ?? null,
                thumbnailIsFallback: $thumb['is_fallback'] ?? false,
            );
        }

        $sort = $filter->sort ?? OfferSort::Relevance;
        usort($cards, fn (PromotedOfferCard $a, PromotedOfferCard $b): int => $this->compareOffers($a->offer, $b->offer, $sort));

        return $cards;
    }

    /**
     * Liczba ofert podpiętych do wskazanych kampanii (klucz: id kampanii).
     *
     * @param  list<int>  $campaignIds
     * @return array<int, int>
     */
    public function countByCampaigns(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $rows = Offer::query()
            ->whereIn('campaign_id', $campaignIds)
            ->whereNotNull('promo_price_grosze')
            ->selectRaw('campaign_id, COUNT(*) as aggregate')
            ->groupBy('campaign_id')
            ->pluck('aggregate', 'campaign_id')
            ->all();

        $counts = [];
        foreach ($campaignIds as $id) {
            $counts[$id] = (int) ($rows[$id] ?? 0);
        }

        return $counts;
    }

    /**
     * Podgląd ofert podpiętych do kampanii (dla panelu administratora przez kontrakt, bez zapytań między modułami).
     *
     * @return list<array{
     *     offer_id: int,
     *     area: Area,
     *     legacy_id: string,
     *     record_name: string,
     *     variant: string,
     *     shop_name: string,
     *     location_name: string,
     *     location_city: string,
     *     price_grosze: int,
     *     promo_price_grosze: int,
     *     promo_from: DateTimeInterface|null,
     *     promo_to: DateTimeInterface|null,
     *     state: OfferState,
     *     free_qty: int,
     *     has_price_history: bool,
     *     publicly_visible: bool,
     * }>
     */
    public function forCampaign(int $campaignId): array
    {
        $offers = Offer::query()
            ->with(['shop', 'location'])
            ->where('campaign_id', $campaignId)
            ->whereNotNull('promo_price_grosze')
            ->orderBy('promo_price_grosze')
            ->orderBy('id')
            ->get();

        if ($offers->isEmpty()) {
            return [];
        }

        $present = [];
        foreach ($offers->groupBy(fn (Offer $o): string => $o->area->value) as $areaValue => $group) {
            $present[$areaValue] = $this->catalog->labels(Area::from($areaValue), $group->pluck('legacy_id')->unique()->values()->all());
        }

        $refs = $this->history->references($offers->filter(fn (Offer $o): bool => $o->promo_from !== null));
        $now = now();

        $rows = [];
        foreach ($offers as $o) {
            $recordName = $present[$o->area->value][$o->legacy_id] ?? $o->legacy_id.' (poza katalogiem)';
            $hasHistory = isset($refs[$o->id]);
            $publiclyVisible = $o->state === OfferState::Published
                && $o->valid_from <= $now
                && $o->valid_to > $now
                && $o->shop->state === ShopState::Active
                && $o->location->active
                && $o->free_qty > 0
                && EffectivePrice::promoActive($o, $now)
                && isset($present[$o->area->value][$o->legacy_id])
                && $hasHistory;

            $rows[] = [
                'offer_id' => $o->id,
                'area' => $o->area,
                'legacy_id' => $o->legacy_id,
                'record_name' => $recordName,
                'variant' => $o->variant,
                'shop_name' => $o->shop->name,
                'location_name' => $o->location->name,
                'location_city' => $o->location->city,
                'price_grosze' => $o->price_grosze,
                'promo_price_grosze' => (int) $o->promo_price_grosze,
                'promo_from' => $o->promo_from,
                'promo_to' => $o->promo_to,
                'state' => $o->state,
                'free_qty' => $o->free_qty,
                'has_price_history' => $hasHistory,
                'publicly_visible' => $publiclyVisible,
            ];
        }

        return $rows;
    }

    /**
     * Posortowana alfabetycznie lista unikalnych miast czynnych placówek aktywnych sklepów.
     *
     * @return list<string>
     */
    public function activeCities(?int $shopId = null): array
    {
        $byKey = [];
        $citiesQuery = Location::query()
            ->where('active', true)
            ->whereHas('shop', fn ($q) => $q->where('state', ShopState::Active->value));
        if ($shopId !== null) {
            $citiesQuery->where('shop_id', $shopId);
        }
        $cities = $citiesQuery->orderBy('city')->pluck('city');

        foreach ($cities as $city) {
            $trimmed = trim((string) $city);
            $key = OfferAvailability::cityKey($trimmed);
            if ($key !== null && ! isset($byKey[$key])) {
                $byKey[$key] = $trimmed;
            }
        }

        $deliveryLocationsQuery = Location::query()
            ->where('active', true)
            ->where('delivery_enabled', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where('delivery_radius_km', '>', 0)
            ->whereHas('shop', fn ($q) => $q->where('state', ShopState::Active->value));
        if ($shopId !== null) {
            $deliveryLocationsQuery->where('shop_id', $shopId);
        }
        $deliveryLocations = $deliveryLocationsQuery->get();

        if ($deliveryLocations->isNotEmpty()) {
            foreach (DeliveryLocality::query()->orderBy('name')->get() as $locality) {
                $trimmed = trim($locality->name);
                $key = OfferAvailability::cityKey($trimmed);
                if ($key === null || isset($byKey[$key])) {
                    continue;
                }
                foreach ($deliveryLocations as $location) {
                    if (LocalDelivery::canDeliverTo($location, $locality)) {
                        $byKey[$key] = $trimmed;
                        break;
                    }
                }
            }
        }

        ksort($byKey, SORT_STRING);

        return array_values($byKey);
    }

    /** @return Builder<Offer> */
    private function visible(): Builder
    {
        return Offer::query()->with(['shop', 'location.activeShippingMethods'])
            ->where('state', OfferState::Published->value)->where('valid_from', '<=', now())->where('valid_to', '>', now())
            ->whereHas('shop', fn ($q) => $q->where('state', ShopState::Active->value))
            ->whereHas('location', fn ($q) => $q->where('active', true))
            ->eligibleForPublicListing()
            ->orderBy('id');
    }

    /**
     * Filtruje oferty według wybranej okolicy (współrzędne + promień przez ST_Distance_Sphere oraz dopasowanie po mieście dla placówek bez współrzędnych).
     *
     * @param  EloquentCollection<int, Offer>  $offers
     * @return array{offers: EloquentCollection<int, Offer>, distances: array<int, float>}
     */
    private function applyLocationFilter(EloquentCollection $offers, ?OfferFilter $filter, ?string $fallbackCity = null): array
    {
        $cityKey = OfferAvailability::cityKey($filter->city ?? $fallbackCity);
        $distances = [];

        if ($filter !== null && $filter->hasCoordinates()) {
            $lat = (float) $filter->latitude;
            $lng = (float) $filter->longitude;
            $distances = $this->locationDistances($lat, $lng, $filter->radiusKm);
            $localities = $cityKey !== null ? OfferAvailability::localitiesForCityKey($cityKey) : [];

            $filtered = $offers->filter(function (Offer $o) use (&$distances, $cityKey, $localities, $lat, $lng): bool {
                $location = $o->location;
                if ($location->latitude !== null && $location->longitude !== null) {
                    if (isset($distances[$o->location_id])) {
                        return true;
                    }
                    if ($cityKey !== null && $location->offersDelivery() && OfferAvailability::matchesLocationCity($location, $cityKey, $localities)) {
                        $distances[$o->location_id] = GeoDistance::km($lat, $lng, $location->latitude, $location->longitude);

                        return true;
                    }

                    return false;
                }

                return $cityKey !== null && OfferAvailability::cityKey($location->city) === $cityKey;
            })->values();

            return ['offers' => $filtered, 'distances' => $distances];
        }

        if ($cityKey !== null) {
            $localities = OfferAvailability::localitiesForCityKey($cityKey);
            $filtered = $offers->filter(
                fn (Offer $o): bool => OfferAvailability::matchesLocationCity($o->location, $cityKey, $localities),
            )->values();

            return ['offers' => $filtered, 'distances' => []];
        }

        return ['offers' => $offers, 'distances' => []];
    }

    /**
     * @param  iterable<Offer>  $offers
     * @return array<int, CampaignSummary>
     */
    private function activeCampaignsFor(iterable $offers): array
    {
        $ids = [];
        foreach ($offers as $offer) {
            if ($offer->campaign_id !== null && EffectivePrice::promoActive($offer)) {
                $ids[] = $offer->campaign_id;
            }
        }

        $ids = array_values(array_unique($ids));

        return $ids === [] ? [] : $this->campaignsContract()->activeByIds($ids);
    }

    private function campaignsContract(): Campaigns
    {
        return $this->campaigns ?? app(Campaigns::class);
    }

    private function inStockEligibility(): InStockEligibility
    {
        return $this->inStock ?? app(InStockEligibility::class);
    }

    /**
     * @param  array{price: int, sinceStart: bool, days: int}|null  $ref
     * @param  array<int, CampaignSummary>  $activeCampaigns
     */
    private function dto(Offer $o, ShopRating $rating, ?array $ref, array $activeCampaigns = [], bool $inStock = false, ?float $distanceKm = null): PublicOffer
    {
        // bez wyznaczalnej ceny odniesienia promocji nie oznaczamy: pokazujemy tylko cenę
        $labelled = $ref !== null && EffectivePrice::promoActive($o);
        $campaign = $labelled && $o->campaign_id !== null ? ($activeCampaigns[$o->campaign_id] ?? null) : null;
        $shopAddress = filled($o->shop->address)
            ? $o->shop->address
            : trim($o->location->address.($o->location->city !== '' ? ', '.$o->location->city : ''), ', ');

        $effectivePrice = EffectivePrice::of($o);
        $canBeShipped = $o->canBeShipped();
        $locationOffersShipping = $o->location->offersShipping();

        return new PublicOffer(
            $o->id, $o->area, $o->legacy_id, $o->variant, $effectivePrice, $o->free_qty, $o->valid_from, $o->valid_to,
            $o->shop_id, $o->shop->name, $o->location_id, $o->location->name, $o->location->address, $o->location->city,
            $o->terms_version,
            regularPriceGrosze: $o->price_grosze,
            promoEndsAt: $labelled ? $o->promo_to : null,
            lowestPriorGrosze: $labelled ? $ref['price'] : null,
            lowestPriorSinceStart: $labelled && $ref['sinceStart'],
            lookbackDays: $ref['days'] ?? 30,
            shopRatingAvg: $rating->average,
            shopRatingCount: $rating->count,
            shopNip: $o->shop->nip,
            shopAddress: $shopAddress !== '' ? $shopAddress : null,
            shopContactEmail: $o->shop->contact_email,
            shopContactPhone: $o->shop->contact_phone,
            campaignId: $campaign?->id,
            campaignSlug: $campaign?->slug,
            campaignBadge: $campaign?->badgeText,
            inStock: $inStock,
            deliveryEnabled: $o->location->offersDelivery(),
            deliveryRadiusKm: $o->location->offersDelivery() ? $o->location->delivery_radius_km : null,
            deliveryFeeGrosze: $o->location->offersDelivery() ? $o->location->delivery_fee_grosze : 0,
            deliveryFreeFromGrosze: $o->location->offersDelivery() ? $o->location->delivery_free_from_grosze : null,
            locationLatitude: $o->location->latitude,
            locationLongitude: $o->location->longitude,
            ean: $o->ean,
            createdAt: $o->created_at,
            shippable: $canBeShipped,
            locationOffersShipping: $locationOffersShipping,
            minShippingFeeGrosze: ($canBeShipped && $locationOffersShipping) ? $o->location->minShippingFeeGrosze() : null,
            shippingFreeFromGrosze: ($canBeShipped && $locationOffersShipping) ? $o->location->minFreeShippingFromGrosze() : null,
            shopSlug: $o->shop->slug,
            lowestDeliveryFeeGrosze: $o->location->lowestDeliveryFeeForOffer($canBeShipped, $effectivePrice),
            pickupAvailable: $o->location->offersPickup(),
            shopReturnPolicy: $o->shop->return_policy,
            distanceKm: $distanceKm,
        );
    }

    private function locationDto(Location $location): PublicShopLocation
    {
        /** @var list<PublicShopShippingMethod> $shippingMethods */
        $shippingMethods = [];
        foreach ($location->activeShippingMethods as $method) {
            $shippingMethods[] = new PublicShopShippingMethod(
                id: $method->id,
                name: $method->name,
                feeGrosze: $method->fee_grosze,
                freeFromGrosze: $method->free_from_grosze,
            );
        }

        $offersDelivery = $location->offersDelivery();
        $address = $location->hide_street_address
            ? null
            : (filled($location->address) ? $location->address : null);

        return new PublicShopLocation(
            id: $location->id,
            name: $location->name,
            city: $location->city,
            address: $address,
            phone: filled($location->phone) ? $location->phone : null,
            openingHours: filled($location->opening_hours) ? $location->opening_hours : null,
            offersDelivery: $offersDelivery,
            deliveryRadiusKm: $offersDelivery ? $location->delivery_radius_km : null,
            deliveryFeeGrosze: $offersDelivery ? $location->delivery_fee_grosze : 0,
            deliveryFreeFromGrosze: $offersDelivery ? $location->delivery_free_from_grosze : null,
            shippingMethods: $shippingMethods,
        );
    }

    /**
     * @param  list<PublicOffer>  $offers
     * @return list<PublicOffer>
     */
    private function sortOffers(array $offers, OfferSort $sort): array
    {
        usort($offers, fn (PublicOffer $a, PublicOffer $b): int => $this->compareOffers($a, $b, $sort));

        return $offers;
    }

    private function compareOffers(PublicOffer $a, PublicOffer $b, OfferSort $sort): int
    {
        return match ($sort) {
            OfferSort::Relevance => [! $a->inStock, $a->priceGrosze, $a->id] <=> [! $b->inStock, $b->priceGrosze, $b->id],
            OfferSort::Nearest => [
                $a->distanceKm === null,
                $a->distanceKm ?? 999999.0,
                ! $a->inStock,
                $a->priceGrosze,
                $a->id,
            ] <=> [
                $b->distanceKm === null,
                $b->distanceKm ?? 999999.0,
                ! $b->inStock,
                $b->priceGrosze,
                $b->id,
            ],
            OfferSort::PriceAsc => [$a->priceGrosze, ! $a->inStock, $a->id] <=> [$b->priceGrosze, ! $b->inStock, $b->id],
            OfferSort::PriceDesc => [$b->priceGrosze, ! $a->inStock, $a->id] <=> [$a->priceGrosze, ! $b->inStock, $b->id],
            OfferSort::Newest => [($b->createdAt ?? $b->validFrom)->getTimestamp(), $b->id] <=> [($a->createdAt ?? $a->validFrom)->getTimestamp(), $a->id],
        };
    }
}
