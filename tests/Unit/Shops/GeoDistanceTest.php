<?php

use App\Domain\Shops\GeoDistance;

it('computes zero distance for identical coordinates', function () {
    expect(GeoDistance::km(52.406374, 16.925168, 52.406374, 16.925168))->toBe(0.0)
        ->and(GeoDistance::roundedKm(52.406374, 16.925168, 52.406374, 16.925168))->toBe(0.0);
});

it('is symmetric between two points', function () {
    $ab = GeoDistance::km(52.229676, 21.012229, 50.064650, 19.944980);
    $ba = GeoDistance::km(50.064650, 19.944980, 52.229676, 21.012229);

    expect(abs($ab - $ba))->toBeLessThan(0.0001);
});

it('calculates haversine distance for known Polish city pairs within tolerance', function (
    string $pair,
    float $lat1,
    float $lon1,
    float $lat2,
    float $lon2,
    float $expectedKm,
    float $toleranceKm,
) {
    $distance = GeoDistance::km($lat1, $lon1, $lat2, $lon2);

    expect(abs($distance - $expectedKm))->toBeLessThanOrEqual($toleranceKm, "Para {$pair}: oczekiwano ~{$expectedKm} km, otrzymano {$distance} km.");
})->with([
    'Warszawa – Kraków' => ['Warszawa – Kraków', 52.229676, 21.012229, 50.064650, 19.944980, 252.4, 3.0],
    'Poznań – Swarzędz' => ['Poznań – Swarzędz', 52.406374, 16.925168, 52.411900, 17.078900, 10.4, 1.5],
    'Gdańsk – Sopot' => ['Gdańsk – Sopot', 54.352025, 18.646638, 54.441581, 18.560096, 11.4, 1.5],
    'Wrocław – Poznań' => ['Wrocław – Poznań', 51.107885, 17.038538, 52.406374, 16.925168, 144.6, 3.0],
]);
