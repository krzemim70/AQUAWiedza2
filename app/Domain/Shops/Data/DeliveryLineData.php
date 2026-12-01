<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\VatRate;
use DateTimeInterface;

/** Pojedyncza pozycja dokumentu dostawy PZ. */
final readonly class DeliveryLineData
{
    public function __construct(
        public int $stockItemId,
        public int $qty,
        public int $unitCostNetGrosze,
        public ?int $unitCostGrossGrosze = null,
        public ?VatRate $vatRate = null,
        public ?DateTimeInterface $expiresAt = null,
        public bool $toQuarantine = false,
        public ?string $batchCode = null,
        public ?string $originDocRef = null,
        public ?int $retailPriceGrosze = null,
        public bool $updateOfferPrice = true,
    ) {}
}
