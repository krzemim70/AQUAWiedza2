<?php

namespace App\Domain\Shops\Data;

/** Publiczne dane czynnej placówki sklepu (miasto, odbiór, dowóz lokalny i wysyłka kurierska). */
final readonly class PublicShopLocation
{
    /**
     * @param  list<PublicShopShippingMethod>  $shippingMethods
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $city,
        public ?string $address,
        public ?string $phone,
        public ?string $openingHours,
        public bool $offersDelivery,
        public ?int $deliveryRadiusKm,
        public int $deliveryFeeGrosze,
        public ?int $deliveryFreeFromGrosze,
        public array $shippingMethods = [],
    ) {}
}
