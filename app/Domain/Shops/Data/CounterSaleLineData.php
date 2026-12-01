<?php

namespace App\Domain\Shops\Data;

/** Pojedyncza pozycja w koszyku sprzedaży stacjonarnej z lady. */
final readonly class CounterSaleLineData
{
    public function __construct(
        public int $stockItemId,
        public int $qty,
        public ?int $unitPriceGrossGrosze = null,
    ) {}
}
