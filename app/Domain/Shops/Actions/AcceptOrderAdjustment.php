<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\EanNumber;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcceptOrderAdjustment
{
    public function __construct(private ResolveAccess $access, private Orders $orders, private EanNumber $ean) {}

    public function handle(User $actor, Order $order): Order
    {
        $decision = $this->access->handle($actor, Feature::ShopCart);
        $decision->allowed || throw new AuthorizationException($decision->message);

        return DB::transaction(function () use ($actor, $order) {
            $order = $this->orders->lock($order);
            $order->user_id === $actor->id || throw new AuthorizationException('Nie możesz zaakceptować korekty tego zamówienia.');

            if ($order->state === OrderState::Confirmed) {
                return $order;
            }
            $order->state === OrderState::AwaitingCustomer || throw ValidationException::withMessages(['order' => 'Zamówienie nie czeka na akceptację korekty.']);
            ($order->customer_due_at === null || $order->customer_due_at->isFuture())
                || throw ValidationException::withMessages(['order' => 'Upłynął termin akceptacji korekty.']);

            $itemsTotal = $order->items()->get()->sum(fn (OrderItem $item) => $item->price_grosze * (int) $item->qty_confirmed);
            $order->total_grosze = $itemsTotal + $order->delivery_fee_grosze + $order->shipping_fee_grosze;
            $order->commission_grosze = $order->commission_bps === 0
                ? 0
                : (int) round($itemsTotal * $order->commission_bps / 10000);
            $order->ean13 ??= $this->ean->next($order->location);
            $order->decided_at = now();
            $order->customer_due_at = null;
            $this->orders->move($order, OrderState::Confirmed, $actor, 'Zaakceptowano korektę ilości');
            $this->orders->notify($order, 'adjustment_accepted');
            $this->orders->notify($order, 'confirmed');

            return $order;
        });
    }
}
