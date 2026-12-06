<?php

namespace App\Domain\Shops\Data;

/** Adres dostawy przekazany przez klienta dla zamówienia z wysyłką kurierską. */
final readonly class ShippingAddressData
{
    public function __construct(
        public string $recipientName,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $phone,
    ) {}
}
