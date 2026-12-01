<?php

namespace App\Domain\Shops\Data;

use Carbon\CarbonImmutable;

/** Typowane podsumowanie partii magazynowej dla innych modułów (bez ujawniania modelu Eloquent). */
final readonly class StockBatchSummary
{
    public function __construct(
        public int $id,
        public int $shopId,
        public int $stockItemId,
        public string $stockItemName,
        public string $variant,
        public int $locationId,
        public ?int $deliveryItemId,
        public ?string $batchCode,
        public ?string $originDocRef,
        public CarbonImmutable $receivedAt,
        public ?string $expiresAt,
        public int $initialQty,
        public int $remainingSellableQty,
        public int $remainingQuarantineQty,
        public int $unitCostNetGrosze,
        public int $unitCostGrossGrosze,
        public bool $expired,
    ) {}
}
