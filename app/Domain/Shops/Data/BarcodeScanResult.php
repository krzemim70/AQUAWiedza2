<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\OrderState;

/**
 * Wynik rozpoznania kodu kreskowego ze skanera na ladzie sklepu:
 * zamówienie Aikwarium (`20..28`), wewnętrzny kod kartoteki (`29...`), fabryczny EAN lub nierozpoznany.
 */
final readonly class BarcodeScanResult
{
    /**
     * @param  list<StockItemSummary>  $stockItemMatches
     */
    public function __construct(
        public string $kind,
        public string $code,
        public bool $found,
        public ?string $message = null,
        public ?int $orderId = null,
        public ?string $orderEan13 = null,
        public ?OrderState $orderState = null,
        public ?int $orderLocationId = null,
        public ?int $orderTotalGrosze = null,
        public ?StockItemSummary $stockItem = null,
        public array $stockItemMatches = [],
        public bool $locationMismatch = false,
    ) {}
}
