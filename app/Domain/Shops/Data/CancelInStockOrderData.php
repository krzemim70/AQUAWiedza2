<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\InStockCancelReason;

/** Dane wejściowe anulowania opłaconego zamówienia „Na stanie” przez sklep. */
final readonly class CancelInStockOrderData
{
    /**
     * @param  array<int, int>  $lossQuantities  mapa `order_item_id => loss_qty` dla pozycji magazynowych przy stracie
     */
    public function __construct(
        public InStockCancelReason $reason,
        public ?string $note = null,
        public ?string $disposalNote = null,
        public array $lossQuantities = [],
        public ?string $idempotencyKey = null,
    ) {}
}
