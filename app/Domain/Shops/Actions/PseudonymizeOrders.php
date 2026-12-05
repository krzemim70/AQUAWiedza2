<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\PaymentAllocation;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\WebhookEvent;
use App\Domain\Shops\Orders;
use Illuminate\Support\Facades\DB;

/**
 * Po terminie (domyślnie 90 dni od stanu końcowego) lub przy usunięciu konta usuwa migawkę kontaktu, odłącza klienta i czyści
 * opisy wolnym tekstem. EAN, daty, stany, kwoty i pozycje zostają. Powtarzalne; odczyt i tak ukrywa kontakt po terminie.
 */
class PseudonymizeOrders
{
    public function __construct(private Orders $orders) {}

    public function handle(?int $userId = null): int
    {
        $count = 0;
        $query = Order::withoutGlobalScopes()->whereNull('pseudonymized_at');
        $ids = ($userId === null ? $query->where('pseudonymize_at', '<=', now()) : $query->where('user_id', $userId))
            ->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$count) {
                $order = Order::withoutGlobalScopes()->lockForUpdate()->find($id);
                if ($order === null || $order->pseudonymized_at !== null) {
                    return;
                }
                $order->contact()->delete();
                DB::table('shop_order_invoices')->where('order_id', $id)->delete();
                $order->messages()->update([
                    'body' => null,
                    'author_id' => null,
                    'pseudonymized_at' => now(),
                ]);
                DB::table('shop_order_message_notices')->where('order_id', $id)->delete();
                $order->events()->update(['reason' => null]);
                $order->events()->where('actor_id', $order->user_id)->update(['actor_id' => null]);
                // Opinia pozostaje przypisana do konta na potrzeby eksportu i usunięcia danych.
                Review::where('order_id', $id)->update(['order_id' => null]);
                $order->forceFill([
                    'user_id' => null,
                    'note' => null,
                    'adjustment_reason' => null,
                    'pickup_code_encrypted' => null,
                    'pseudonymized_at' => now(),
                ]);
                $order->version++;
                $order->save();
                $this->scrubPaymentWebhookPiiForOrder($id);
                $this->orders->event($order, $order->state, null, 'Pseudonimizacja danych klienta');
                $count++;
            });
        }

        // wysyłka bez zamówień z klientem nie musi już wskazywać użytkownika
        $checkouts = Checkout::whereNotNull('user_id');
        if ($userId !== null) {
            $checkouts->where('user_id', $userId);
        }
        $checkouts->whereDoesntHave('orders', fn ($q) => $q->whereNull('pseudonymized_at'))->update(['user_id' => null]);

        // intencje płatności odłączamy od konta po pseudonimizacji powiązanych zamówień (kwoty i identyfikatory zostają pod księgowość/DAC7)
        $intents = PaymentIntent::whereNotNull('user_id');
        if ($userId !== null) {
            $intents->where('user_id', $userId);
        }
        $intents->whereDoesntHave('allocations.order', fn ($q) => $q->whereNull('pseudonymized_at'))
            ->update(['user_id' => null]);

        return $count;
    }

    private function scrubPaymentWebhookPiiForOrder(int $orderId): void
    {
        $txIds = PaymentIntent::query()
            ->whereIn('id', PaymentAllocation::where('order_id', $orderId)->pluck('payment_intent_id'))
            ->whereNotNull('provider_tx_id')
            ->pluck('provider_tx_id')
            ->all();

        if ($txIds === []) {
            return;
        }

        $piiKeys = ['buyer_email', 'payer_email', 'payer_name', 'payer_phone', 'customer_email', 'customer_name'];
        foreach (WebhookEvent::whereIn('provider_tx_id', $txIds)->get() as $event) {
            $payload = $event->payload;
            $changed = false;
            foreach ($piiKeys as $key) {
                if (array_key_exists($key, $payload)) {
                    unset($payload[$key]);
                    $changed = true;
                }
            }
            if ($changed) {
                $event->forceFill(['payload' => $payload])->save();
            }
        }
    }
}
