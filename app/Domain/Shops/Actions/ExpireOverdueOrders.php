<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Jobs\ProcessPaymentRefundJob;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentAllocation;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Orders;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ExpireOverdueOrders
{
    public function __construct(
        private Orders $orders,
        private ?Settings $settings = null,
    ) {}

    public function handle(): int
    {
        $now = now();
        $count = 0;

        /** @var array<string, mixed> $inStockPolicy */
        $inStockPolicy = ($this->settings ?? app(Settings::class))->get(SettingKey::ShopInStockPolicy);
        $autoExpirePaidReady = (bool) ($inStockPolicy['auto_expire_paid_ready'] ?? false);

        $count += $this->expireByDeadline(
            state: OrderState::New,
            field: 'decision_due_at',
            reason: 'Upłynął termin decyzji sklepu.',
            now: $now,
        );
        $count += $this->expireByDeadline(
            state: OrderState::AwaitingCustomer,
            field: 'customer_due_at',
            reason: 'Upłynął termin akceptacji korekty.',
            now: $now,
        );
        $count += $this->expireUnpaidOnline($now);
        $count += $this->expireReadyForPickup($now, $autoExpirePaidReady);

        return $count;
    }

    /**
     * @param  'decision_due_at'|'customer_due_at'  $field
     */
    private function expireByDeadline(OrderState $state, string $field, string $reason, Carbon $now): int
    {
        $count = 0;
        $query = Order::query()
            ->select('id')
            ->where('state', $state)
            ->where($field, '<=', $now);

        foreach ($query->lazyById() as $candidate) {
            $count += DB::transaction(function () use ($candidate, $state, $field, $reason, $now): int {
                $order = Order::lockForUpdate()->find($candidate->id);
                if ($order === null || $order->state !== $state) {
                    return 0;
                }

                $dueAt = $field === 'decision_due_at' ? $order->decision_due_at : $order->customer_due_at;
                if ($dueAt === null || $dueAt->greaterThan($now)) {
                    return 0;
                }

                if ($order->state->holdsReservation()) {
                    $this->orders->resolveReservations($order, 'released');
                }

                $this->finalizeExpiredOrder($order, $reason);

                return 1;
            });
        }

        return $count;
    }

    private function expireUnpaidOnline(Carbon $now): int
    {
        $reason = 'Upłynął termin płatności online.';
        $count = 0;

        $query = Order::query()
            ->select('id')
            ->where('state', OrderState::Confirmed)
            ->where('payment_due_at', '<=', $now)
            ->where('payment_mode', PaymentMode::Online)
            ->where('paid_grosze', 0);

        foreach ($query->lazyById() as $candidate) {
            $count += DB::transaction(function () use ($candidate, $reason, $now): int {
                $order = Order::lockForUpdate()->find($candidate->id);
                if ($order === null || $order->state !== OrderState::Confirmed) {
                    return 0;
                }
                if ($order->payment_mode !== PaymentMode::Online || $order->paid_grosze > 0) {
                    return 0;
                }

                $dueAt = $order->payment_due_at;
                if ($dueAt === null || $dueAt->greaterThan($now)) {
                    return 0;
                }

                $this->orders->resolveReservations($order, 'released');
                $this->expirePaymentIntents($order, $now);
                $this->finalizeExpiredOrder($order, $reason);

                return 1;
            });
        }

        return $count;
    }

    private function expireReadyForPickup(Carbon $now, bool $autoExpirePaidReady): int
    {
        $reason = 'Upłynął termin odbioru zamówienia.';
        $count = 0;

        $query = Order::query()
            ->select('id')
            ->where('state', OrderState::Ready)
            ->where('pickup_due_at', '<=', $now);

        if (! $autoExpirePaidReady) {
            $query->where('payment_mode', PaymentMode::AtPickup);
        }

        foreach ($query->lazyById() as $candidate) {
            $count += DB::transaction(function () use ($candidate, $reason, $now, $autoExpirePaidReady): int {
                $order = Order::lockForUpdate()->find($candidate->id);
                if ($order === null || $order->state !== OrderState::Ready) {
                    return 0;
                }

                $dueAt = $order->pickup_due_at;
                if ($dueAt === null || $dueAt->greaterThan($now)) {
                    return 0;
                }

                if ($order->payment_mode === PaymentMode::Online) {
                    if (! $autoExpirePaidReady) {
                        return 0;
                    }

                    $this->orders->resolveReservations($order, 'released');

                    if ($order->paid_grosze > $order->refunded_grosze) {
                        $this->schedulePickupExpiredRefund($order, $reason, $now);
                    }
                } else {
                    $this->orders->resolveReservations($order, 'released');
                }

                $this->finalizeExpiredOrder($order, $reason);

                return 1;
            });
        }

        return $count;
    }

    private function expirePaymentIntents(Order $order, Carbon $now): void
    {
        $intentIds = PaymentAllocation::where('order_id', $order->id)->pluck('payment_intent_id')->unique()->all();
        if ($intentIds === []) {
            return;
        }

        PaymentIntent::whereIn('id', $intentIds)
            ->whereIn('status', [PaymentIntent::STATUS_CREATED, PaymentIntent::STATUS_PENDING])
            ->where('expires_at', '<=', $now)
            ->update(['status' => PaymentIntent::STATUS_EXPIRED]);
    }

    private function schedulePickupExpiredRefund(Order $order, string $reason, Carbon $now): void
    {
        $allocation = PaymentAllocation::where('order_id', $order->id)->latest('id')->first();
        if ($allocation === null) {
            return;
        }

        $refundKey = "expire-ready-order-{$order->id}";
        if (PaymentRefund::where('idempotency_key', $refundKey)->exists()) {
            return;
        }

        /** @var array<string, mixed> $billing */
        $billing = ($this->settings ?? app(Settings::class))->get(SettingKey::ShopBilling);
        $reverseCommission = (bool) ($billing['refund_reverses_commission'] ?? true);

        $refund = PaymentRefund::create([
            'order_id' => $order->id,
            'payment_intent_id' => $allocation->payment_intent_id,
            'shop_id' => $order->shop_id,
            'idempotency_key' => $refundKey,
            'amount_grosze' => $order->paid_grosze - $order->refunded_grosze,
            'commission_refund_grosze' => $reverseCommission ? max(0, $order->commission_grosze - $order->refunded_commission_grosze) : 0,
            'reason_code' => 'pickup_expired',
            'note' => $reason,
            'status' => PaymentRefund::STATUS_PENDING,
            'initiated_by' => null,
            'requested_at' => $now,
        ]);

        $refundId = $refund->id;
        DB::afterCommit(static fn () => ProcessPaymentRefundJob::dispatch($refundId));
    }

    private function finalizeExpiredOrder(Order $order, string $reason): void
    {
        // Wygaśnięcie nieopłaconego koszyka ani nieodebrania przez klienta nie jest anulowaniem sklepu.
        $order->forceFill([
            'note' => $reason,
            'cancelled_by_shop' => false,
        ]);
        $this->orders->move($order, OrderState::Closed, null, $reason);
        $this->orders->notify($order, 'expired');
    }
}
