<?php

namespace App\Domain\Shops;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\Location;

final class OfferAvailability
{
    public static function cityKey(?string $city): ?string
    {
        $key = trim(Catalog::fold($city ?? ''));

        return $key === '' ? null : $key;
    }

    /**
     * Miejscowości dostawy pasujące do znormalizowanego klucza nazwy miasta.
     *
     * @return list<DeliveryLocality>
     */
    public static function localitiesForCityKey(?string $cityKey): array
    {
        if ($cityKey === null) {
            return [];
        }

        $candidates = DeliveryLocality::query()
            ->where('name', $cityKey)
            ->get();

        if ($candidates->isEmpty()) {
            $candidates = DeliveryLocality::query()
                ->get()
                ->filter(static fn (DeliveryLocality $locality): bool => self::cityKey($locality->name) === $cityKey)
                ->values();
        }

        return array_values($candidates->all());
    }

    /**
     * @param  list<DeliveryLocality>  $localities
     */
    public static function matchesLocationCity(Location $location, string $cityKey, array $localities = []): bool
    {
        if (self::cityKey($location->city) === $cityKey) {
            return true;
        }

        if (! $location->offersDelivery() || $localities === []) {
            return false;
        }

        foreach ($localities as $locality) {
            if (LocalDelivery::canDeliverTo($location, $locality)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<DeliveryLocality>  $localities
     */
    public static function matchesOfferCity(PublicOffer $offer, string $cityKey, array $localities = []): bool
    {
        if (self::cityKey($offer->locationCity) === $cityKey) {
            return true;
        }

        if (! $offer->offersDelivery() || $localities === []) {
            return false;
        }

        foreach ($localities as $locality) {
            $distance = GeoDistance::roundedKm(
                (float) $offer->locationLatitude,
                (float) $offer->locationLongitude,
                $locality->latitude,
                $locality->longitude,
                1,
            );
            if ($distance <= (float) $offer->deliveryRadiusKm) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<PublicOffer>  $offers
     * @param  list<DeliveryLocality>|null  $localities
     */
    public static function firstIn(array $offers, ?string $cityKey, ?array $localities = null): ?PublicOffer
    {
        if ($cityKey !== null && $localities === null) {
            $anyOffersDelivery = false;
            foreach ($offers as $offer) {
                if ($offer->freeQty > 0 && $offer->offersDelivery()) {
                    $anyOffersDelivery = true;
                    break;
                }
            }
            $localities = $anyOffersDelivery ? self::localitiesForCityKey($cityKey) : [];
        }

        foreach ($offers as $offer) {
            if ($offer->freeQty > 0 && ($cityKey === null || self::matchesOfferCity($offer, $cityKey, $localities))) {
                return $offer;
            }
        }

        return null;
    }
}
