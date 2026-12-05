<?php

namespace App\Domain\Shops\Data;

/** Pojedyncza pozycja wsadowej synchronizacji stanów i cen z systemu sklepu. */
final readonly class SyncShopStockItemData
{
    public function __construct(
        public int $index,
        public ?int $offerId = null,
        public ?int $locationId = null,
        public ?string $externalSku = null,
        public ?int $physicalQty = null,
        public ?int $freeQty = null,
        public ?int $priceGrosze = null,
        public ?string $ean = null,
        public bool $hasEan = false,
    ) {}
}
