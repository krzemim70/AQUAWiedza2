<?php

namespace App\Domain\Shops;

/**
 * Odległość w linii prostej po powierzchni kuli (wzór haversine) w kilometrach.
 */
final class GeoDistance
{
    public const EARTH_RADIUS_KM = 6371.0088;

    public static function km(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $latFrom = deg2rad($lat1);
        $lonFrom = deg2rad($lon1);
        $latTo = deg2rad($lat2);
        $lonTo = deg2rad($lon2);

        $deltaLat = $latTo - $latFrom;
        $deltaLon = $lonTo - $lonFrom;

        $a = sin($deltaLat / 2) ** 2
            + cos($latFrom) * cos($latTo) * sin($deltaLon / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return self::EARTH_RADIUS_KM * $c;
    }

    public static function roundedKm(float $lat1, float $lon1, float $lat2, float $lon2, int $precision = 1): float
    {
        return round(self::km($lat1, $lon1, $lat2, $lon2), $precision);
    }
}
