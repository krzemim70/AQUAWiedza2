<?php

namespace App\Domain\Shops\Data;

/** Wejście akcji storna sprzedaży z lady (`VoidCounterSale`). */
final readonly class VoidCounterSaleData
{
    public function __construct(
        public string $reason,
        public ?string $idempotencyKey = null,
    ) {}
}
