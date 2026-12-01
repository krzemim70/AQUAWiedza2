<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use Carbon\CarbonImmutable;

/** Typowane podsumowanie wpisu straty magazynowej (RW) dla innych modułów. */
final readonly class StockLossSummary
{
    public function __construct(
        public int $id,
        public int $shopId,
        public int $locationId,
        public ?int $orderId,
        public ?string $protocolNo,
        public int $stockItemId,
        public string $stockItemName,
        public ?int $batchId,
        public StockLossPool $sourcePool,
        public int $qty,
        public StockLossReason $reason,
        public int $unitCostNetGrosze,
        public int $totalCostNetGrosze,
        public ?string $note,
        public ?string $disposalNote,
        public CarbonImmutable $occurredAt,
    ) {}
}
