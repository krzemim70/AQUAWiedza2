<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\Data\Payments\ParsedWebhookEvent;
use App\Domain\Shops\Data\Payments\PaymentWebhookSignatureException;
use App\Domain\Shops\Jobs\ProcessPaymentRefundJob;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentAllocation;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Models\WebhookEvent;
use App\Domain\Shops\Orders;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Idempotentna obsługa webhooka operatora płatności:
 * 1) Weryfikacja podpisu przed jakimkolwiek zapisem domenowym,
 * 2) Deduplikacja przez `UNIQUE(provider, event_id)`,
 * 3) Walidacja kwoty co do grosza i waluty, przejście `Confirmed → Paid` lub automatyczny zwrot przy spóźnionej wpłacie.
 */
class HandlePaymentWebhook
{
    public function __construct(
        private PaymentGateway $gateway,
        private Orders $orders,
        private ?PanelAlerts $alerts = null,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    /**
     * @param  array<string, string>  $headers
     */
    public function handle(string $provider, string $rawBody, array $headers, ?string $sourceIp = null): WebhookEvent
    {
        if ($provider !== $this->gateway->providerKey()) {
            Log::warning('Odebrano webhook dla nieaktywnego operatora płatności.', ['provider' => $provider]);

            throw new PaymentWebhookSignatureException('Nieaktywny operator płatności.');
        }

        try {
            $parsed = $this->gateway->verifyAndParseWebhook($rawBody, $headers, $sourceIp);
        } catch (PaymentWebhookSignatureException $e) {
            Log::warning('Odrzucono webhook płatności z błędnym podpisem lub formatem.', [
                'provider' => $provider,
                'reason' => $e->getMessage(),
            ]);

            throw $e;
        }

        return DB::transaction(function () use ($provider, $parsed): WebhookEvent {
            $existing = WebhookEvent::where('provider', $provider)
                ->where('event_id', $parsed->eventId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            $now = now();
            $event = WebhookEvent::create([
                'provider' => $provider,
                'event_id' => $parsed->eventId,
                'provider_tx_id' => $parsed->providerTxId,
                'event_type' => $parsed->eventType,
                'payload' => $parsed->rawPayload,
                'status' => WebhookEvent::STATUS_PROCESSED,
                'received_at' => $now,
                'processed_at' => null,
            ]);

            if (str_starts_with($parsed->eventType, 'refund.')) {
                $this->handleRefundEvent($parsed, $event, $now);

                return $event->refresh();
            }

            $intent = PaymentIntent::where('provider', $provider)
                ->where('provider_tx_id', $parsed->providerTxId)
                ->lockForUpdate()
                ->first();

            if ($intent === null) {
                $event->forceFill([
                    'status' => WebhookEvent::STATUS_IGNORED,
                    'error_message' => 'Nieznana transakcja płatności.',
                    'processed_at' => $now,
                ])->save();

                return $event->refresh();
            }

            if ($parsed->status === PaymentIntent::STATUS_SUCCEEDED) {
                $this->handlePaymentSucceeded($intent, $parsed, $event, $now);

                return $event->refresh();
            }

            if (in_array($parsed->status, [PaymentIntent::STATUS_FAILED, PaymentIntent::STATUS_EXPIRED], true)) {
                if ($intent->status !== PaymentIntent::STATUS_SUCCEEDED) {
                    $intent->forceFill(['status' => $parsed->status])->save();
                }

                $event->forceFill(['processed_at' => $now])->save();

                return $event->refresh();
            }

            $event->forceFill([
                'status' => WebhookEvent::STATUS_IGNORED,
                'error_message' => "Nieobsługiwany status zdarzenia: {$parsed->status}.",
                'processed_at' => $now,
            ])->save();

            return $event->refresh();
        });
    }

    private function handlePaymentSucceeded(PaymentIntent $intent, ParsedWebhookEvent $parsed, WebhookEvent $event, Carbon $now): void
    {
        if (strtoupper($parsed->currency) !== strtoupper($intent->currency) || $parsed->amountGrosze !== $intent->amount_grosze) {
            $event->forceFill([
                'status' => WebhookEvent::STATUS_FAILED,
                'error_message' => "Niezgodność kwoty lub waluty (oczekiwano {$intent->amount_grosze} {$intent->currency}, otrzymano {$parsed->amountGrosze} {$parsed->currency}).",
                'processed_at' => $now,
            ])->save();

            return;
        }

        $allocations = PaymentAllocation::where('payment_intent_id', $intent->id)
            ->orderBy('order_id')
            ->get();

        $orderIds = $allocations->pluck('order_id')->unique()->sort()->values()->all();
        $lockedOrders = Order::whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $paidAt = Carbon::instance($parsed->occurredAt);
        $intent->forceFill([
            'status' => PaymentIntent::STATUS_SUCCEEDED,
            'paid_at' => $intent->paid_at ?? $paidAt,
        ])->save();

        foreach ($allocations as $allocation) {
            $order = $lockedOrders->get($allocation->order_id);
            if ($order === null) {
                continue;
            }

            if ($order->paid_grosze >= $allocation->gross_grosze) {
                continue;
            }

            if ($order->state->isFinal()) {
                // Wyścig: wpłata dotarła po wygaśnięciu lub zamknięciu zamówienia — nie wznawiamy rezerwacji, zlecamy 100% zwrot.
                $order->forceFill([
                    'paid_grosze' => $allocation->gross_grosze,
                    'paid_at' => $paidAt,
                ])->save();

                ($this->cashflow ?? app(CashflowRecorder::class))->recordOrderPaid($order);

                $refundKey = "late-payment-{$intent->id}-{$order->id}";
                $refund = PaymentRefund::where('idempotency_key', $refundKey)->first();
                if ($refund === null) {
                    $refund = PaymentRefund::create([
                        'order_id' => $order->id,
                        'payment_intent_id' => $intent->id,
                        'shop_id' => $order->shop_id,
                        'idempotency_key' => $refundKey,
                        'amount_grosze' => $allocation->gross_grosze,
                        'commission_refund_grosze' => $allocation->commission_grosze,
                        'reason_code' => 'late_payment_after_expiry',
                        'note' => 'Automatyczny zwrot po spóźnionej wpłacie na zamknięte zamówienie.',
                        'status' => PaymentRefund::STATUS_PENDING,
                        'initiated_by' => null,
                        'requested_at' => $now,
                    ]);

                    $order->increment('version');
                    $this->orders->event($order, $order->state, null, 'Spóźniona wpłata po wygaśnięciu — zlecono automatyczny zwrot 100%');
                    $refundId = $refund->id;
                    DB::afterCommit(static fn () => ProcessPaymentRefundJob::dispatch($refundId));
                    $this->orders->notify($order, 'late_payment_refunded');
                }

                continue;
            }

            if ($order->state !== OrderState::Confirmed) {
                continue;
            }

            $order->forceFill([
                'paid_grosze' => $allocation->gross_grosze,
                'paid_at' => $paidAt,
                'payment_due_at' => null,
            ]);

            $this->orders->move($order, OrderState::Paid, null, 'Potwierdzono płatność online');
            ($this->cashflow ?? app(CashflowRecorder::class))->recordOrderPaid($order);
            $this->orders->notify($order, 'paid');
            if ($order->isInStock()) {
                $this->orders->notify($order, 'paid_in_stock');
                ($this->alerts ?? app(PanelAlerts::class))->orderSubmitted($order->shop_id, $order->id);
                app(EnqueueShopWebhook::class)->forOrderCreated($order);
            }
        }

        $event->forceFill(['processed_at' => $now])->save();
    }

    private function handleRefundEvent(ParsedWebhookEvent $parsed, WebhookEvent $event, Carbon $now): void
    {
        if ($parsed->providerRefundId === null) {
            $event->forceFill([
                'status' => WebhookEvent::STATUS_IGNORED,
                'error_message' => 'Brak identyfikatora zwrotu w zdarzeniu.',
                'processed_at' => $now,
            ])->save();

            return;
        }

        $refund = PaymentRefund::where('provider_refund_id', $parsed->providerRefundId)->first();
        if ($refund === null) {
            $event->forceFill([
                'status' => WebhookEvent::STATUS_IGNORED,
                'error_message' => 'Nieznany zwrot płatności.',
                'processed_at' => $now,
            ])->save();

            return;
        }

        $lockedOrder = Order::lockForUpdate()->findOrFail($refund->order_id);
        $lockedRefund = PaymentRefund::lockForUpdate()->findOrFail($refund->id);

        if ($lockedRefund->status !== PaymentRefund::STATUS_SUCCEEDED) {
            if ($parsed->status === PaymentRefund::STATUS_SUCCEEDED) {
                $lockedRefund->forceFill([
                    'status' => PaymentRefund::STATUS_SUCCEEDED,
                    'completed_at' => Carbon::instance($parsed->occurredAt),
                    'failure_reason' => null,
                ])->save();

                $lockedOrder->forceFill([
                    'refunded_grosze' => min($lockedOrder->paid_grosze, $lockedOrder->refunded_grosze + $lockedRefund->amount_grosze),
                    'refunded_commission_grosze' => min(
                        $lockedOrder->commission_grosze,
                        $lockedOrder->refunded_commission_grosze + $lockedRefund->commission_refund_grosze,
                    ),
                ])->save();

                ($this->cashflow ?? app(CashflowRecorder::class))->recordPaymentRefund($lockedOrder, $lockedRefund);
            } elseif ($parsed->status === PaymentRefund::STATUS_FAILED) {
                $lockedRefund->forceFill([
                    'status' => PaymentRefund::STATUS_FAILED,
                    'failure_reason' => $parsed->failureReason !== null ? mb_substr($parsed->failureReason, 0, 255) : 'Zwrot odrzucony przez operatora.',
                ])->save();
            }
        }

        $event->forceFill(['processed_at' => $now])->save();
    }
}
