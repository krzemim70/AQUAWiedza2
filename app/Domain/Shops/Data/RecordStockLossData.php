<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use DateTimeInterface;

/** Wejście akcji rejestracji straty magazynowej (śnięcie, przeterminowanie, uszkodzenie). */
final readonly class RecordStockLossData
{
    public function __construct(
        public StockLossPool $sourcePool,
        public int $qty,
        public StockLossReason $reason,
        public ?int $batchId = null,
        public ?int $orderId = null,
        public ?string $note = null,
        public ?string $disposalNote = null,
        public ?DateTimeInterface $occurredAt = null,
        public ?string $idempotencyKey = null,
    ) {}
}
