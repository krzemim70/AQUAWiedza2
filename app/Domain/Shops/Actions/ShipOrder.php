<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Data\ShipOrderData;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Models\User;

/** Oznacza zamówienie z wysyłką kurierską jako „Wysłane”, zapisuje przewoźnika oraz numer przesyłki i powiadamia klienta. */
class ShipOrder
{
    public function __construct(private AdvanceOrder $advance) {}

    public function handle(User|ShopApiActor $actor, Order $order, ShipOrderData $data): Order
    {
        return $this->advance->handle(
            actor: $actor,
            order: $order,
            to: OrderState::Shipped,
            shippingCarrier: $data->carrier,
            trackingNumber: $data->trackingNumber,
        );
    }
}
