<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\StockItem;

/** Wynik wyszukania pozycji kartoteki po kodzie kreskowym dla API sklepu. */
final readonly class StockItemByCodeResult
{
    /**
     * @param  list<Offer>  $offers
     */
    public function __construct(
        public string $matchedBy,
        public StockItem $stockItem,
        public array $offers,
    ) {}
}
