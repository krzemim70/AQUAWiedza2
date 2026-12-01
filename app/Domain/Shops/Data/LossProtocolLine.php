<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\StockUnit;
use Carbon\CarbonImmutable;

/** Pojedyncza pozycja Protokołu strat (RW). */
final readonly class LossProtocolLine
{
    /**
     * @param  list<array{batch_id: int|null, batch_code: string|null, origin_doc_ref: string|null, qty: int, unit_cost_net_grosze: int, total_cost_net_grosze: int}>  $batchAllocations
     */
    public function __construct(
        public int $lossId,
        public int $stockItemId,
        public string $itemName,
        public string $variant,
        public StockUnit $unit,
        public StockLossPool $sourcePool,
        public int $qty,
        public StockLossReason $reason,
        public int $unitCostNetGrosze,
        public int $totalCostNetGrosze,
        public ?int $batchId,
        public ?string $batchCode,
        public ?string $originDocRef,
        public ?int $orderId,
        public ?string $note,
        public ?string $disposalNote,
        public CarbonImmutable $occurredAt,
        public array $batchAllocations = [],
    ) {}
}
