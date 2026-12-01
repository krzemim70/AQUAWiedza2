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

        foreach ([
            [OrderState::New, 'decision_due_at', 'Upłynął termin decyzji sklepu.', false],
            [OrderState::AwaitingCustomer, 'customer_due_at', 'Upłynął termin akceptacji korekty.', false],
            [OrderState::Confirmed, 'payment_due_at', 'Upłynął termin płatności online.', true],
            [OrderState::Ready, 'pickup_due_at', 'Upłynął termin odbioru zamówienia.', false],
        ] as [$state, $field, $reason, $unpaidOnlineOnly]) {
            $pickup = $state === OrderState::Ready;
            $query = Order::query()->select('id')->where('state', $state)->where($field, '<=', $now);
            if ($unpaidOnlineOnly) {
                $query->where('payment_mode', PaymentMode::Online)->where('paid_grosze', 0);
            } elseif ($pickup && ! $autoExpirePaidReady) {
                $query->where('payment_mode', PaymentMode::AtPickup);
            }

            foreach ($query->lazyById() as $candidate) {
                $count += DB::transaction(function () use ($candidate, $state, $field, $reason, $now, $pickup, $unpaidOnlineOnly, $autoExpirePaidReady): int {
                    $order = Order::lockForUpdate()->find($candidate->id);
                    if ($order === null || $order->state !== $state) {
                        return 0;
                    }
                    if ($unpaidOnlineOnly && ($order->payment_mode !== PaymentMode::Online || $order->paid_grosze > 0)) {
                        return 0;
                    }
                    if ($pickup && ! $autoExpirePaidReady && $order->payment_mode !== PaymentMode::AtPickup) {
                        return 0;
                    }
                    $dueAt = $order->{$field};
                    if ($dueAt === null || $dueAt->greaterThan($now)) {
                        return 0;
                    }

                    if ($order->state->holdsReservation()) {
                        $this->orders->resolveReservations($order, 'released');
                    }

                    if ($unpaidOnlineOnly) {
                        $intentIds = PaymentAllocation::where('order_id', $order->id)->pluck('payment_intent_id')->unique()->all();
                        if ($intentIds !== []) {
                            PaymentIntent::whereIn('id', $intentIds)
                                ->whereIn('status', [PaymentIntent::STATUS_CREATED, PaymentIntent::STATUS_PENDING])
                                ->where('expires_at', '<=', $now)
                                ->update(['status' => PaymentIntent::STATUS_EXPIRED]);
                        }
                    }

                    if ($pickup && $autoExpirePaidReady && $order->payment_mode === PaymentMode::Online && $order->paid_grosze > $order->refunded_grosze) {
                        $allocation = PaymentAllocation::where('order_id', $order->id)->latest('id')->first();
                        if ($allocation !== null) {
                            $refundKey = "expire-ready-order-{$order->id}";
                            $refund = PaymentRefund::where('idempotency_key', $refundKey)->first();
                            if ($refund === null) {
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
                        }
                    }

                    // Wygaśnięcie nieopłaconego koszyka ani nieodebrania przez klienta nie jest anulowaniem sklepu.
                    $order->forceFill([
                        'note' => $reason,
                        'cancelled_by_shop' => false,
                    ]);
                    $this->orders->move($order, OrderState::Closed, null, $reason);
                    $this->orders->notify($order, 'expired');

                    return 1;
                });
            }
        }

        return $count;
    }
}
