<?php

namespace App\Domain\Shops\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Zdarzenie utworzenia zamówień po wysłaniu koszyka. */
class OrdersPlaced implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $userId,
        public readonly int $ordersCount,
    ) {}
}
