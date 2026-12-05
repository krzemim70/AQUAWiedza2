<?php

namespace App\Domain\Shops\Data;

/** Pozycja szkicu dostawy PZ z faktury KSeF XML wraz z dopasowaniem i porównaniem ceny zakupu. */
final readonly class KsefDraftLine
{
    public function __construct(
        public ParsedKsefInvoiceLine $source,
        public ?int $matchedStockItemId,
        public ?string $matchedStockItemName,
        public string $matchSource,
        public ?int $previousCostNetGrosze,
        public ?int $previousCostGrossGrosze,
        public ?int $currentRetailPriceGrosze,
        public ?int $costDiffNetGrosze,
        public ?float $costDiffPercent,
    ) {}
}
