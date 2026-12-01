<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;

/** Typowane podsumowanie pozycji sprzedaży z lady w kontrakcie `ShopStock`. */
final readonly class CounterSaleItemSummary
{
    public function __construct(
        public int $id,
        public int $stockItemId,
        public string $nameSnapshot,
        public string $variantSnapshot,
        public StockUnit $unitSnapshot,
        public int $qty,
        public int $unitPriceGrossGrosze,
        public int $lineTotalGrossGrosze,
        public VatRate $vatRate,
        public int $costNetGrosze,
        public int $costGrossGrosze,
    ) {}
}
