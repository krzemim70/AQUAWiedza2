<?php

namespace App\Domain\Shops\Data;

final readonly class LocationData
{
    /**
     * @param  list<ShippingMethodData>|null  $shippingMethods  null = nie zmieniaj istniejących metod wysyłki
     */
    public function __construct(
        public string $name,
        public string $address,
        public string $city,
        public ?string $phone = null,
        public ?string $openingHours = null,
        public bool $active = true,
        public ?float $latitude = null,
        public ?float $longitude = null,
        public bool $deliveryEnabled = false,
        public ?int $deliveryRadiusKm = null,
        public int $deliveryFeeGrosze = 0,
        public ?int $deliveryFreeFromGrosze = null,
        public ?array $shippingMethods = null,
        public bool $hideStreetAddress = false,
        public ?string $postalCode = null,
    ) {}
}
