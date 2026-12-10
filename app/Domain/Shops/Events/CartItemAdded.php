<?php

namespace App\Domain\Shops\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Zdarzenie dodania pozycji oferty do koszyka. */
class CartItemAdded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $userId,
        public readonly int $offerId,
        public readonly int $shopId,
        public readonly int $qty,
    ) {}
}
