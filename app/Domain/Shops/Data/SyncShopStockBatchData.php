<?php

namespace App\Domain\Shops\Data;

use DateTimeInterface;

/** Wejście wsadowej synchronizacji stanów i cen (`POST /api/v1/shop/stock/batch`). */
final readonly class SyncShopStockBatchData
{
    public const MODE_PHYSICAL_MINUS_RESERVED = 'physical_minus_reserved';

    public const MODE_EXPLICIT_FREE = 'explicit_free';

    /**
     * @param  list<SyncShopStockItemData>  $items
     */
    public function __construct(
        public string $quantityMode,
        public ?DateTimeInterface $sourceCapturedAt,
        public array $items,
    ) {}
}
