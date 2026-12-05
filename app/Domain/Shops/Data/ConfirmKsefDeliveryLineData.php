<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use DateTimeInterface;

/** Zatwierdzana pozycja szkicu dostawy PZ z faktury XML KSeF (FA(3)). */
final readonly class ConfirmKsefDeliveryLineData
{
    public function __construct(
        public string $supplierItemName,
        public int $qty,
        public int $unitCostNetGrosze,
        public ?int $unitCostGrossGrosze = null,
        public VatRate $vatRate = VatRate::Rate23,
        public ?int $stockItemId = null,
        public bool $createPrivateItem = false,
        public ?string $newItemName = null,
        public ?string $newItemEan = null,
        public ?string $newItemSku = null,
        public StockUnit $newItemUnit = StockUnit::Pcs,
        public ?int $retailPriceGrosze = null,
        public ?DateTimeInterface $expiresAt = null,
        public bool $toQuarantine = false,
        public ?string $batchCode = null,
        public ?string $originDocRef = null,
        public bool $saveMapping = true,
    ) {}
}
