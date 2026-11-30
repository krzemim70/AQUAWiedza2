<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Orders;
use Illuminate\Support\Facades\DB;

class ExpireOverdueOrders
{
    public function __construct(private Orders $orders) {}

    public function handle(): int
    {
        $now = now();
        $count = 0;

        foreach ([
            [OrderState::New, 'decision_due_at', 'Upłynął termin decyzji sklepu.'],
            [OrderState::AwaitingCustomer, 'customer_due_at', 'Upłynął termin akceptacji korekty.'],
            [OrderState::Ready, 'pickup_due_at', 'Upłynął termin odbioru zamówienia.'],
        ] as [$state, $field, $reason]) {
            $pickup = $state === OrderState::Ready;
            $query = Order::query()->select('id')->where('state', $state)->where($field, '<=', $now);
            if ($pickup) {
                $query->where('payment_mode', PaymentMode::AtPickup);
            }

            foreach ($query->lazyById() as $candidate) {
                $count += DB::transaction(function () use ($candidate, $state, $field, $reason, $now, $pickup): int {
                    $order = Order::lockForUpdate()->find($candidate->id);
                    if ($order === null || $order->state !== $state || ($pickup && $order->payment_mode !== PaymentMode::AtPickup)) {
                        return 0;
                    }
                    $dueAt = $order->{$field};
                    if ($dueAt === null || $dueAt->greaterThan($now)) {
                        return 0;
                    }

                    if ($order->state->holdsReservation()) {
                        $this->orders->resolveReservations($order, 'released');
                    }
                    $order->note = $reason;
                    $this->orders->move($order, OrderState::Closed, null, $reason);
                    $this->orders->notify($order, 'expired');

                    return 1;
                });
            }
        }

        return $count;
    }
}
