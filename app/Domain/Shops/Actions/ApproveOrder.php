<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sklep zatwierdza całe zamówienie: sprawdza bieżące warunki i ilości wszystkich pozycji, rezerwuje je razem
 * (dostępna → zarezerwowana) i nadaje numer EAN-13, w jednej transakcji. Cokolwiek zawiedzie, nic się nie zmienia.
 * Powtórzenie zatwierdzonego zamówienia nie ma skutku.
 */
class ApproveOrder
{
    public function __construct(private Access $access, private Orders $orders, private EanNumber $ean) {}

    public function handle(User $actor, Order $order): Order
    {
        return DB::transaction(function () use ($actor, $order) {
            $order = $this->orders->lock($order);
            $this->access->authorizeMember($actor, $order->shop_id);

            if ($order->state === OrderState::Confirmed) {
                return $order;
            }
            $order->state === OrderState::New || throw ValidationException::withMessages(['order' => 'Zamówienie nie jest już nowe, więc nie można go zatwierdzić.']);

            $items = $order->items()->get();
            $this->orders->reserve($order, $actor, $items, $items->pluck('qty', 'id')->all());

            $order->ean13 = $this->ean->next($order->location);
            $order->decided_at = now();
            $order->decision_due_at = null;
            $this->orders->move($order, OrderState::Confirmed, $actor);
            $this->orders->notify($order, 'confirmed');

            return $order;
        });
    }
}
