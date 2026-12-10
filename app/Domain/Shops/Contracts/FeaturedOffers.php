<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\FeaturedOfferCard;
use App\Domain\Shops\Data\FeaturedOfferGroups;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Data\ShopCategorySummary;
use App\Domain\Shops\GeoDistance;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\OfferAvailability;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Kontrakt publicznego odczytu ofert promowanych („Promowane”) w dwóch grupach:
 * „Z dostawą do Ciebie” oraz „Ze sklepów w okolicy”.
 */
class FeaturedOffers
{
    public function __construct(
        private PublicOffers $publicOffers,
        private Catalog $catalog,
        private Settings $settings,
    ) {}

    /** @param list<string> $recent */
    public function forHome(?string $city = null, array $recent = [], bool $personalized = false): FeaturedOfferGroups
    {
        $config = $this->config();

        return $this->grouped(
            placement: FeaturedPlacement::Home,
            city: $city,
            recent: $recent,
            personalized: $personalized,
            limitPerGroup: max(1, (int) ($config['home_limit'] ?? 8)),
        );
    }

    public function forCategory(?ShopCategorySummary $category, ?string $city = null): FeaturedOfferGroups
    {
        $config = $this->config();

        return $this->grouped(
            placement: FeaturedPlacement::Category,
            city: $city,
            area: $category?->area,
            category: $category,
            limitPerGroup: max(1, (int) ($config['category_limit'] ?? 3)),
        );
    }

    public function forProduct(Area $area, ?string $city = null, ?int $excludeOfferId = null): FeaturedOfferGroups
    {
        $config = $this->config();

        return $this->grouped(
            placement: FeaturedPlacement::Product,
            city: $city,
            area: $area,
            limitPerGroup: max(1, (int) ($config['product_limit'] ?? 4)),
            excludeOfferId: $excludeOfferId,
        );
    }

    /** @param list<string> $recent */
    public function grouped(
        FeaturedPlacement $placement,
        ?string $city = null,
        ?Area $area = null,
        ?ShopCategorySummary $category = null,
        ?int $limitPerGroup = null,
        ?int $excludeOfferId = null,
        array $recent = [],
        bool $personalized = false,
    ): FeaturedOfferGroups {
        $config = $this->config();
        $nearbyRadiusKm = max(1, (int) ($config['nearby_radius_km'] ?? 30));
        $limit = max(1, $limitPerGroup ?? (int) ($config['home_limit'] ?? 8));
        $normalizedCity = self::normalizeCity($city);
        $cityKey = OfferAvailability::cityKey($normalizedCity);

        $placements = $placement === FeaturedPlacement::All
            ? array_map(static fn (FeaturedPlacement $p): string => $p->value, FeaturedPlacement::cases())
            : [$placement->value, FeaturedPlacement::All->value];

        /** @var EloquentCollection<int, FeaturedOffer> $rows */
        $rows = FeaturedOffer::query()
            ->activeAt(now())
            ->whereIn('placement', $placements)
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->get();

        if ($rows->isEmpty()) {
            return new FeaturedOfferGroups([], [], $normalizedCity, $nearbyRadiusKm);
        }

        /** @var array<int, FeaturedOffer> $uniqueRows */
        $uniqueRows = [];
        foreach ($rows as $row) {
            if (! isset($uniqueRows[$row->offer_id])) {
                $uniqueRows[$row->offer_id] = $row;
            }
        }

        $publicById = $this->publicOffers->forOffers(array_keys($uniqueRows));
        if ($publicById === []) {
            return new FeaturedOfferGroups([], [], $normalizedCity, $nearbyRadiusKm);
        }

        $fieldMap = $this->catalog->categoryFieldMap();
        if ($personalized) {
            $areas = array_unique(array_map(static fn (string $key): string => explode(':', $key, 2)[0], $recent));
            $classFields = ['fauna' => 'Typ', 'equipment' => 'kategoria_glowna', 'care' => 'kategoria_zadania', 'decorations' => 'rodzaj'];
            $classes = [];
            foreach ($recent as $key) {
                $area = explode(':', $key, 2)[0];
                $field = $classFields[$area] ?? null;
                if ($field !== null) {
                    $classes[$area] = array_merge($classes[$area] ?? [], $fieldMap[$key]['values'][$field] ?? []);
                }
            }
            uasort($uniqueRows, static function (FeaturedOffer $a, FeaturedOffer $b) use ($publicById, $areas, $cityKey, $classFields, $classes, $fieldMap): int {
                $rank = static function (FeaturedOffer $row) use ($publicById, $areas, $cityKey, $classFields, $classes, $fieldMap): int {
                    $offer = $publicById[$row->offer_id] ?? null;
                    if ($offer === null) {
                        return 3;
                    }
                    $area = $offer->area->value;
                    $field = $classFields[$area] ?? null;
                    $values = $field !== null ? ($fieldMap[$area.':'.$offer->legacyId]['values'][$field] ?? []) : [];
                    if (array_intersect($classes[$area] ?? [], $values) !== []) {
                        return 0;
                    }
                    if (in_array($area, $areas, true)) {
                        return 1;
                    }

                    return $cityKey !== null && OfferAvailability::cityKey($offer->locationCity) === $cityKey ? 2 : 3;
                };

                return $rank($a) <=> $rank($b);
            });
        }

        $localities = $cityKey !== null ? OfferAvailability::localitiesForCityKey($cityKey) : [];

        /** @var list<array{featured: FeaturedOffer, offer: PublicOffer, name: string}> $deliverySelection */
        $deliverySelection = [];
        /** @var list<array{featured: FeaturedOffer, offer: PublicOffer, name: string}> $nearbySelection */
        $nearbySelection = [];

        foreach ($uniqueRows as $offerId => $featured) {
            if ($excludeOfferId !== null && $offerId === $excludeOfferId) {
                continue;
            }

            $offer = $publicById[$offerId] ?? null;
            if ($offer === null || $offer->freeQty <= 0) {
                continue;
            }

            if ($area !== null && $offer->area !== $area) {
                continue;
            }

            $entry = $fieldMap[$offer->area->value.':'.$offer->legacyId] ?? null;
            if ($entry === null) {
                continue;
            }

            if ($category !== null && ! $category->matchesEntry($offer->area, $entry['values'])) {
                continue;
            }

            if ($this->qualifiesForDeliveryGroup($offer, $cityKey, $localities)) {
                if (count($deliverySelection) < $limit) {
                    $deliverySelection[] = [
                        'featured' => $featured,
                        'offer' => $offer,
                        'name' => $entry['name'],
                    ];
                }

                continue;
            }

            if ($this->qualifiesForNearbyGroup($offer, $cityKey, $localities, $nearbyRadiusKm)) {
                if (count($nearbySelection) < $limit) {
                    $nearbySelection[] = [
                        'featured' => $featured,
                        'offer' => $offer,
                        'name' => $entry['name'],
                    ];
                }
            }
        }

        if ($deliverySelection === [] && $nearbySelection === []) {
            return new FeaturedOfferGroups([], [], $normalizedCity, $nearbyRadiusKm);
        }

        $thumbnails = $this->thumbnailsFor([...$deliverySelection, ...$nearbySelection]);

        $withDelivery = array_map(
            static function (array $item) use ($thumbnails): FeaturedOfferCard {
                $thumb = $thumbnails[$item['offer']->area->value.':'.$item['offer']->legacyId.':'.$item['offer']->shopId] ?? null;

                return new FeaturedOfferCard(
                    featuredId: $item['featured']->id,
                    offer: $item['offer'],
                    recordName: $item['name'],
                    thumbnailUrl: $thumb['url'] ?? null,
                    placement: $item['featured']->placement,
                    source: $item['featured']->source,
                    priority: $item['featured']->priority,
                    withDelivery: true,
                    thumbnailIsFallback: $thumb['is_fallback'] ?? false,
                );
            },
            $deliverySelection,
        );

        $nearbyLocal = array_map(
            static function (array $item) use ($thumbnails): FeaturedOfferCard {
                $thumb = $thumbnails[$item['offer']->area->value.':'.$item['offer']->legacyId.':'.$item['offer']->shopId] ?? null;

                return new FeaturedOfferCard(
                    featuredId: $item['featured']->id,
                    offer: $item['offer'],
                    recordName: $item['name'],
                    thumbnailUrl: $thumb['url'] ?? null,
                    placement: $item['featured']->placement,
                    source: $item['featured']->source,
                    priority: $item['featured']->priority,
                    withDelivery: false,
                    thumbnailIsFallback: $thumb['is_fallback'] ?? false,
                );
            },
            $nearbySelection,
        );

        return new FeaturedOfferGroups(
            withDelivery: $withDelivery,
            nearbyLocal: $nearbyLocal,
            city: $normalizedCity,
            nearbyRadiusKm: $nearbyRadiusKm,
        );
    }

    /**
     * Grupa 1 („Z dostawą do Ciebie”): wysyłka kurierska albo dowóz lokalny obejmujący miasto użytkownika.
     *
     * @param  list<DeliveryLocality>  $localities
     */
    private function qualifiesForDeliveryGroup(PublicOffer $offer, ?string $cityKey, array $localities): bool
    {
        if ($offer->offersShipping()) {
            return true;
        }

        if ($cityKey === null || ! $offer->offersDelivery()) {
            return false;
        }

        return OfferAvailability::matchesOfferCity($offer, $cityKey, $localities);
    }

    /**
     * Grupa 2 („Ze sklepów w okolicy”): oferty niewysyłalne ze sklepów w mieście lub promieniu użytkownika (bez miasta: cała Polska).
     *
     * @param  list<DeliveryLocality>  $localities
     */
    private function qualifiesForNearbyGroup(
        PublicOffer $offer,
        ?string $cityKey,
        array $localities,
        int $nearbyRadiusKm,
    ): bool {
        if ($cityKey === null) {
            return true;
        }

        if (OfferAvailability::cityKey($offer->locationCity) === $cityKey) {
            return true;
        }

        if ($offer->locationLatitude === null || $offer->locationLongitude === null || $localities === []) {
            return false;
        }

        foreach ($localities as $locality) {
            $distance = GeoDistance::roundedKm(
                $offer->locationLatitude,
                $offer->locationLongitude,
                $locality->latitude,
                $locality->longitude,
                1,
            );
            if ($distance <= (float) $nearbyRadiusKm) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{featured: FeaturedOffer, offer: PublicOffer, name: string}>  $items
     * @return array<string, array{url: string, is_fallback: bool, is_test: bool, shop_name: string|null}>
     */
    private function thumbnailsFor(array $items): array
    {
        return $this->catalog->offerThumbnails(
            array_map(
                static fn (array $item): array => [
                    'area' => $item['offer']->area,
                    'legacy_id' => $item['offer']->legacyId,
                    'shop_id' => $item['offer']->shopId,
                ],
                $items,
            ),
        );
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        /** @var array<string, mixed> */
        return (array) $this->settings->get(SettingKey::ShopFeatured);
    }

    private static function normalizeCity(?string $city): ?string
    {
        if ($city === null) {
            return null;
        }

        $trimmed = trim($city);

        return $trimmed === '' ? null : $trimmed;
    }
}
