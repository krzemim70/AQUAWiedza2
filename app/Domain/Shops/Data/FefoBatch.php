<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockBatch;
use DateTimeInterface;

/** Niemutowalny widok partii magazynowej dla czystego kalkulatora FEFO (bez zależności od Eloquent). */
final readonly class FefoBatch
{
    public function __construct(
        public int $id,
        public DateTimeInterface $receivedAt,
        public ?DateTimeInterface $expiresAt,
        public int $remainingSellableQty,
        public int $remainingQuarantineQty,
        public int $unitCostNetGrosze,
        public int $unitCostGrossGrosze,
        public ?string $batchCode = null,
        public ?string $originDocRef = null,
    ) {}

    public static function fromStockBatch(StockBatch $batch): self
    {
        return new self(
            id: $batch->id,
            receivedAt: $batch->received_at,
            expiresAt: $batch->expires_at,
            remainingSellableQty: $batch->remaining_sellable_qty,
            remainingQuarantineQty: $batch->remaining_quarantine_qty,
            unitCostNetGrosze: $batch->unit_cost_net_grosze,
            unitCostGrossGrosze: $batch->unit_cost_gross_grosze,
            batchCode: $batch->batch_code,
            originDocRef: $batch->origin_doc_ref,
        );
    }
}
