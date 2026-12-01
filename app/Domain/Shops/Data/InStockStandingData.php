<?php

namespace App\Domain\Shops\Data;

use Carbon\CarbonImmutable;

/** Bieżący wskaźnik anulowań zamówień „Na stanie” oraz stan zawieszenia sklepu. */
final readonly class InStockStandingData
{
    public function __construct(
        public int $shopId,
        public string $shopName,
        public int $windowDays,
        public int $paidInStockCount,
        public int $cancelledInStockCount,
        public int $cancelledSinceRestoreCount,
        public int $rateBps,
        public float $ratePercent,
        public int $maxBps,
        public int $minOrders,
        public bool $exceedsThreshold,
        public bool $suspended,
        public ?CarbonImmutable $suspendedAt = null,
        public ?string $suspensionReason = null,
        public ?CarbonImmutable $restoredAt = null,
    ) {}
}
