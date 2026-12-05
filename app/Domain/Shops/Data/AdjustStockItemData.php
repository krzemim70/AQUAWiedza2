<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StockMovement;

/**
 * Wejście akcji korekty stanu pozycji magazynowej (`sellable_qty` i opcjonalnie `quarantine_qty`).
 */
final readonly class AdjustStockItemData
{
    public function __construct(
        public int $expectedVersion,
        public int $newSellableQty,
        public ?int $newQuarantineQty = null,
        public ?string $reason = null,
        public ?string $idempotencyKey = null,
        public string $kind = StockMovement::KIND_ADJUST,
    ) {}
}
