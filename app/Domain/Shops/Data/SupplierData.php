<?php

namespace App\Domain\Shops\Data;

/** Wejście akcji zapisu dostawcy (hurtowni lub hodowcy) w kartotece sklepu. */
final readonly class SupplierData
{
    public function __construct(
        public string $name,
        public ?string $nip = null,
        public ?string $email = null,
        public ?string $phone = null,
        public int $defaultPaymentDays = 14,
        public bool $active = true,
    ) {}
}
