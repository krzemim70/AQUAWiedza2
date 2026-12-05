<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\Data\Payments\CreateSplitPaymentCommand;
use App\Domain\Shops\Data\Payments\PaymentAllocationItem;
use App\Domain\Shops\Data\Payments\PaymentGatewayException;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentAllocation;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\OnlinePayments;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy (lub idempotentnie zwraca) intencję płatności online z podziałem (split) na subkonta sklepów.
 * Kwoty przetwarzane są wyłącznie jako liczby całkowite w groszach.
 */
class CreatePaymentIntent
{
    public function __construct(
        private PaymentGateway $gateway,
        private Settings $settings,
    ) {}

    /**
     * @param  list<Order>  $orders
     */
    public function handle(
        User $actor,
        array $orders,
        string $idempotencyKey,
        ?string $returnUrl = null,
        ?string $notifyUrl = null,
    ): PaymentIntent {
        Validator::make(['key' => $idempotencyKey], [
            'key' => ['required', 'string', 'min:8', 'max:64'],
        ])->validate();

        if (! OnlinePayments::isAvailable()) {
            throw ValidationException::withMessages(['payment' => 'Płatności online są obecnie wyłączone.']);
        }

        if ($orders === []) {
            throw ValidationException::withMessages(['orders' => 'Wskaż co najmniej jedno zamówienie do opłacenia online.']);
        }

        $orderIds = array_values(array_unique(array_map(static fn (Order $o): int => $o->id, $orders)));
        sort($orderIds);

        $provider = $this->gateway->providerKey();
        /** @var array<string, mixed> $policy */
        $policy = $this->settings->get(SettingKey::ShopInStockPolicy);
        $fallbackMinutes = (int) ($policy['checkout_payment_minutes'] ?? 15);

        /** @var array{intent: PaymentIntent, command: CreateSplitPaymentCommand|null} $reserved */
        $reserved = DB::transaction(function () use ($actor, $orderIds, $idempotencyKey, $provider, $fallbackMinutes, $returnUrl, $notifyUrl) {
            $existing = PaymentIntent::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->user_id !== $actor->id) {
                    throw new AuthorizationException('Brak dostępu do wskazanej intencji płatności.');
                }

                return ['intent' => $existing, 'command' => null];
            }

            $lockedOrders = Order::whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get();
            if ($lockedOrders->count() !== count($orderIds)) {
                throw ValidationException::withMessages(['orders' => 'Nie znaleziono wszystkich wskazanych zamówień.']);
            }

            $now = now();
            $shopIds = [];
            $checkoutIds = [];
            $earliestDueAt = null;
            $totalGrosze = 0;

            foreach ($lockedOrders as $order) {
                if ($order->user_id !== $actor->id) {
                    throw new AuthorizationException('Nie możesz opłacić cudzego zamówienia.');
                }
                if ($order->payment_mode !== PaymentMode::Online) {
                    throw ValidationException::withMessages(['orders' => "Zamówienie #{$order->id} nie jest skonfigurowane do płatności online."]);
                }
                if ($order->state !== OrderState::Confirmed || $order->paid_grosze > 0) {
                    throw ValidationException::withMessages(['orders' => "Zamówienie #{$order->id} nie oczekuje na płatność online."]);
                }
                if ($order->payment_due_at !== null && $order->payment_due_at->lte($now)) {
                    throw ValidationException::withMessages(['orders' => "Upłynął termin opłacenia zamówienia #{$order->id}."]);
                }

                $shopIds[] = $order->shop_id;
                $checkoutIds[] = $order->checkout_id;
                $totalGrosze += $order->total_grosze;

                if ($order->payment_due_at !== null && ($earliestDueAt === null || $order->payment_due_at->lt($earliestDueAt))) {
                    $earliestDueAt = $order->payment_due_at->copy();
                }
            }

            $accounts = MerchantAccount::query()
                ->whereIn('shop_id', array_values(array_unique($shopIds)))
                ->where('provider', $provider)
                ->where('kyc_status', MerchantAccount::STATUS_VERIFIED)
                ->get()
                ->keyBy('shop_id');

            $allocations = [];
            foreach ($lockedOrders as $order) {
                $account = $accounts->get($order->shop_id);
                if ($account === null) {
                    throw ValidationException::withMessages([
                        'orders' => "Sklep dla zamówienia #{$order->id} nie ma zweryfikowanego konta operatora płatności.",
                    ]);
                }

                $commission = min($order->total_grosze, max(0, $order->commission_grosze));
                $netShop = $order->total_grosze - $commission;
                $allocations[] = new PaymentAllocationItem(
                    orderId: $order->id,
                    shopId: $order->shop_id,
                    externalMerchantId: $account->external_merchant_id,
                    grossGrosze: $order->total_grosze,
                    commissionGrosze: $commission,
                    netShopGrosze: $netShop,
                    description: 'Zamówienie '.($order->ean13 ?? "#{$order->id}"),
                );
            }

            $uniqueCheckouts = array_values(array_unique($checkoutIds));
            $checkoutId = count($uniqueCheckouts) === 1 ? $uniqueCheckouts[0] : null;
            $expiresAt = $earliestDueAt ?? $now->copy()->addMinutes($fallbackMinutes);

            $intent = PaymentIntent::create([
                'checkout_id' => $checkoutId,
                'user_id' => $actor->id,
                'provider' => $provider,
                'idempotency_key' => $idempotencyKey,
                'status' => PaymentIntent::STATUS_CREATED,
                'amount_grosze' => $totalGrosze,
                'currency' => 'PLN',
                'expires_at' => $expiresAt,
            ]);

            foreach ($allocations as $item) {
                PaymentAllocation::create([
                    'payment_intent_id' => $intent->id,
                    'order_id' => $item->orderId,
                    'shop_id' => $item->shopId,
                    'external_merchant_id' => $item->externalMerchantId,
                    'gross_grosze' => $item->grossGrosze,
                    'commission_grosze' => $item->commissionGrosze,
                    'net_shop_grosze' => $item->netShopGrosze,
                ]);
            }

            $command = new CreateSplitPaymentCommand(
                idempotencyKey: $idempotencyKey,
                checkoutId: $checkoutId,
                totalGrosze: $totalGrosze,
                currency: 'PLN',
                description: count($lockedOrders) === 1
                    ? 'Aikwarium — zamówienie '.($lockedOrders[0]->ean13 ?? "#{$lockedOrders[0]->id}")
                    : 'Aikwarium — zamówienia ('.count($lockedOrders).')',
                buyerEmail: $actor->email,
                returnUrl: $returnUrl ?? url('/zamowienia'),
                notifyUrl: $notifyUrl ?? url("/webhooki/platnosci/{$provider}"),
                expiresAt: Carbon::instance($expiresAt),
                allocations: $allocations,
            );

            return ['intent' => $intent, 'command' => $command];
        });

        $intent = $reserved['intent'];
        $command = $reserved['command'];
        if ($command === null) {
            return $intent->refresh();
        }

        try {
            $result = $this->gateway->createSplitPayment($command);
        } catch (PaymentGatewayException $e) {
            Log::error('Nie udało się utworzyć płatności u operatora.', [
                'payment_intent_id' => $intent->id,
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            $intent->forceFill(['status' => PaymentIntent::STATUS_FAILED])->save();

            throw ValidationException::withMessages([
                'payment' => 'Nie udało się zainicjować płatności online. Spróbuj ponownie.',
            ]);
        }

        $intent->forceFill([
            'provider_tx_id' => $result->providerTxId,
            'status' => $result->status,
            'redirect_url' => $result->redirectUrl,
        ])->save();

        return $intent->refresh();
    }
}
