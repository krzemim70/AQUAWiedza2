<?php

namespace App\Domain\Shops\Data;

/**
 * Adres dostawy przekazany przez klienta dla zamówienia z dowozem lokalnym.
 */
final readonly class DeliveryAddressData
{
    public function __construct(
        public int $localityId,
        public string $street,
        public string $postalCode,
    ) {}
}
