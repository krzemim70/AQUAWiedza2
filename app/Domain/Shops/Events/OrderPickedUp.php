<?php

namespace App\Domain\Shops\Events;

use App\Domain\Shops\Data\PickedUpOrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Zdarzenie odebrania zamówienia przez klienta (wysyłane wyłącznie po zatwierdzeniu transakcji). */
class OrderPickedUp implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /**
     * @param  list<PickedUpOrderItem>  $items
     */
    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly int $shopId,
        public readonly string $shopName,
        public readonly CarbonImmutable $pickedUpAt,
        public readonly array $items,
    ) {}
}
