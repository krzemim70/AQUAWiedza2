<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\Data\Payments\PaymentGatewayException;
use App\Domain\Shops\Data\Payments\RefundSplitCommand;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\PaymentAllocation;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentRefund;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Wykonuje pojedynczą dyspozycję zwrotu u operatora płatności (idempotentnie, bez trzymania blokad SQL na czas wywołania zewnętrznego).
 */
class ProcessPaymentRefund
{
    public function __construct(
        private PaymentGateway $gateway,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    public function handle(PaymentRefund $refund): PaymentRefund
    {
        /** @var array{command: RefundSplitCommand, refund_id: int, order_id: int}|null $prepared */
        $prepared = DB::transaction(function () use ($refund) {
            $lockedOrder = Order::lockForUpdate()->findOrFail($refund->order_id);
            $lockedRefund = PaymentRefund::lockForUpdate()->findOrFail($refund->id);

            if ($lockedRefund->status === PaymentRefund::STATUS_SUCCEEDED) {
                return null;
            }

            $intent = PaymentIntent::findOrFail($lockedRefund->payment_intent_id);
            $allocation = PaymentAllocation::where('payment_intent_id', $intent->id)
                ->where('order_id', $lockedOrder->id)
                ->first();

            if ($intent->provider_tx_id === null || $allocation === null) {
                $lockedRefund->forceFill([
                    'status' => PaymentRefund::STATUS_FAILED,
                    'failure_reason' => 'Brak danych źródłowej transakcji płatniczej dla zwrotu.',
                ])->save();

                return null;
            }

            $lockedRefund->forceFill([
                'status' => PaymentRefund::STATUS_PROCESSING,
                'failure_reason' => null,
            ])->save();

            return [
                'refund_id' => $lockedRefund->id,
                'order_id' => $lockedOrder->id,
                'command' => new RefundSplitCommand(
                    idempotencyKey: $lockedRefund->idempotency_key,
                    providerTxId: $intent->provider_tx_id,
                    externalMerchantId: $allocation->external_merchant_id,
                    orderId: $lockedOrder->id,
                    amountGrosze: $lockedRefund->amount_grosze,
                    commissionRefundGrosze: $lockedRefund->commission_refund_grosze,
                    currency: $intent->currency,
                    reasonCode: $lockedRefund->reason_code,
                    note: $lockedRefund->note,
                ),
            ];
        });

        if ($prepared === null) {
            return $refund->refresh();
        }

        try {
            $result = $this->gateway->refund($prepared['command']);
        } catch (PaymentGatewayException $e) {
            Log::error('Błąd zlecenia zwrotu u operatora płatności.', [
                'refund_id' => $prepared['refund_id'],
                'order_id' => $prepared['order_id'],
                'error' => $e->getMessage(),
            ]);

            return DB::transaction(function () use ($prepared, $e): PaymentRefund {
                Order::lockForUpdate()->findOrFail($prepared['order_id']);
                $lockedRefund = PaymentRefund::lockForUpdate()->findOrFail($prepared['refund_id']);
                if ($lockedRefund->status !== PaymentRefund::STATUS_SUCCEEDED) {
                    $lockedRefund->forceFill([
                        'status' => PaymentRefund::STATUS_FAILED,
                        'failure_reason' => mb_substr($e->getMessage(), 0, 255),
                    ])->save();
                }

                return $lockedRefund;
            });
        }

        return DB::transaction(function () use ($prepared, $result): PaymentRefund {
            $lockedOrder = Order::lockForUpdate()->findOrFail($prepared['order_id']);
            $lockedRefund = PaymentRefund::lockForUpdate()->findOrFail($prepared['refund_id']);

            if ($lockedRefund->status === PaymentRefund::STATUS_SUCCEEDED) {
                return $lockedRefund;
            }

            $lockedRefund->forceFill([
                'provider_refund_id' => $result->providerRefundId !== '' ? $result->providerRefundId : $lockedRefund->provider_refund_id,
                'status' => $result->status,
                'failure_reason' => $result->failureReason !== null ? mb_substr($result->failureReason, 0, 255) : null,
                'completed_at' => $result->status === PaymentRefund::STATUS_SUCCEEDED ? now() : null,
            ])->save();

            if ($result->status === PaymentRefund::STATUS_SUCCEEDED) {
                $lockedOrder->forceFill([
                    'refunded_grosze' => min($lockedOrder->paid_grosze, $lockedOrder->refunded_grosze + $lockedRefund->amount_grosze),
                    'refunded_commission_grosze' => min(
                        $lockedOrder->commission_grosze,
                        $lockedOrder->refunded_commission_grosze + $lockedRefund->commission_refund_grosze,
                    ),
                ])->save();

                ($this->cashflow ?? app(CashflowRecorder::class))->recordPaymentRefund($lockedOrder, $lockedRefund);
            }

            return $lockedRefund;
        });
    }
}
