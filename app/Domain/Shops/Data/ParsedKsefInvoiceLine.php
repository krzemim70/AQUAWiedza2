<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;

/** Pojedyncza sparsowana pozycja faktury zakupowej XML KSeF (FA(3)). */
final readonly class ParsedKsefInvoiceLine
{
    public function __construct(
        public int $lineNumber,
        public string $name,
        public ?string $ean,
        public ?string $sku,
        public StockUnit $unit,
        public string $rawUnit,
        public int $qty,
        public int $unitCostNetGrosze,
        public int $unitCostGrossGrosze,
        public int $discountGrosze,
        public VatRate $vatRate,
        public string $rawVatRate,
    ) {}
}
