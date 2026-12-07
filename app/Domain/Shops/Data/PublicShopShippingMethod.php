<?php

namespace App\Domain\Shops\Data;

/** Publiczny opis aktywnej metody wysyłki kurierskiej placówki sklepu. */
final readonly class PublicShopShippingMethod
{
    public function __construct(
        public int $id,
        public string $name,
        public int $feeGrosze,
        public ?int $freeFromGrosze = null,
    ) {}
}
