<?php

namespace App\Domain\Shops\Data;

/** Dane wejściowe konfiguracji metody wysyłki kurierskiej przy placówce sklepu. */
final readonly class ShippingMethodData
{
    public function __construct(
        public string $name,
        public int $feeGrosze,
        public ?int $freeFromGrosze = null,
        public bool $active = true,
        public int $sortOrder = 0,
        public ?int $id = null,
    ) {}
}
