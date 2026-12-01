<?php

namespace App\Domain\Shops;

use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\Location;

/**
 * Reguły dowozu lokalnego z placówki: zasięg, opłata oraz formatowanie odległości i komunikatów.
 */
final class LocalDelivery
{
    public static function distanceKm(Location $location, DeliveryLocality $locality): ?float
    {
        if ($location->latitude === null || $location->longitude === null) {
            return null;
        }

        return GeoDistance::roundedKm(
            $location->latitude,
            $location->longitude,
            $locality->latitude,
            $locality->longitude,
            1,
        );
    }

    public static function canDeliverTo(Location $location, DeliveryLocality $locality): bool
    {
        if (! $location->offersDelivery()) {
            return false;
        }

        $distance = self::distanceKm($location, $locality);

        return $distance !== null && $distance <= (float) $location->delivery_radius_km;
    }

    public static function outOfRangeMessage(int $radiusKm, float $distanceKm): string
    {
        return "Ta placówka dowozi do {$radiusKm} km — Twoja miejscowość jest w odległości ".self::formatKm($distanceKm).' km.';
    }

    public static function formatKm(float $km): string
    {
        return rtrim(rtrim(number_format(round($km, 1), 1, ',', ' '), '0'), ',');
    }
}
