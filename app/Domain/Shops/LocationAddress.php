<?php

namespace App\Domain\Shops;

use Illuminate\Validation\ValidationException;

/**
 * Reguły pełnego adresu i współrzędnych placówki dla ofert z odbiorem osobistym.
 */
final class LocationAddress
{
    public static function hasBuildingNumber(?string $address): bool
    {
        if ($address === null) {
            return false;
        }

        $trimmed = trim($address);

        return $trimmed !== '' && preg_match('/\d/', $trimmed) === 1;
    }

    public static function normalizePostalCode(?string $postalCode): ?string
    {
        if ($postalCode === null) {
            return null;
        }

        $trimmed = trim($postalCode);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function isValidPostalCode(?string $postalCode): bool
    {
        $normalized = self::normalizePostalCode($postalCode);

        return $normalized !== null && preg_match('/^\d{2}-\d{3}$/', $normalized) === 1;
    }

    public static function hasCompletePickupData(
        ?string $address,
        ?string $postalCode,
        ?string $city,
        ?float $latitude,
        ?float $longitude,
    ): bool {
        return self::hasBuildingNumber($address)
            && self::isValidPostalCode($postalCode)
            && trim((string) $city) !== ''
            && $latitude !== null
            && $longitude !== null
            && $latitude >= -90.0
            && $latitude <= 90.0
            && $longitude >= -180.0
            && $longitude <= 180.0;
    }

    /**
     * Rozbija wklejone z mapy współrzędne (np. „50.0614, 19.9366” albo „50.0614 19.9366”) na szerokość i długość.
     *
     * @return array{latitude: float, longitude: float}|null
     */
    public static function parseCoordinates(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $parts = preg_split('/\s*[,;]\s*|\s+/', $trimmed);
        if (! is_array($parts) || count($parts) !== 2) {
            throw ValidationException::withMessages([
                'coordinates' => 'Podaj współrzędne w formacie „50.0614, 19.9366” (szerokość i długość oddzielone przecinkiem lub spacją).',
            ]);
        }

        $latRaw = trim($parts[0]);
        $lngRaw = trim($parts[1]);

        if (
            preg_match('/^-?\d+(?:\.\d+)?$/', $latRaw) !== 1
            || preg_match('/^-?\d+(?:\.\d+)?$/', $lngRaw) !== 1
        ) {
            throw ValidationException::withMessages([
                'coordinates' => 'Współrzędne muszą być liczbami dziesiętnymi z kropką, np. „50.0614, 19.9366”.',
            ]);
        }

        $lat = (float) $latRaw;
        $lng = (float) $lngRaw;

        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            throw ValidationException::withMessages([
                'coordinates' => 'Współrzędne są poza dopuszczalnym zakresem (-90..90 oraz -180..180).',
            ]);
        }

        return [
            'latitude' => round($lat, 6),
            'longitude' => round($lng, 6),
        ];
    }

    public static function formatCoordinates(?float $latitude, ?float $longitude): ?string
    {
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return rtrim(rtrim(number_format($latitude, 6, '.', ''), '0'), '.')
            .', '
            .rtrim(rtrim(number_format($longitude, 6, '.', ''), '0'), '.');
    }
}
