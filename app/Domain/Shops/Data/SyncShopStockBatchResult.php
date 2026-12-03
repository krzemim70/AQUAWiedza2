<?php

namespace App\Domain\Shops\Data;

use Illuminate\Support\Carbon;

/** Wynik całego wsadu synchronizacji stanów i cen sklepu. */
final readonly class SyncShopStockBatchResult
{
    /**
     * @param  list<SyncShopStockItemResult>  $results
     */
    public function __construct(
        public Carbon $syncedAt,
        public Carbon $freshUntil,
        public bool $shopInStockEligible,
        public int $updatedCount,
        public int $unchangedCount,
        public int $failedCount,
        public array $results,
    ) {}
}
