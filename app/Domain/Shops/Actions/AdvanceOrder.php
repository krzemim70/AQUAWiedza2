<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kolejny krok realizacji zależnie od sposobu płatności i trybu realizacji. Powtórzenie osiągniętego kroku nie ma skutku.
 */
class AdvanceOrder
{
    public const MAX_PICKUP_CODE_ATTEMPTS = 5;

    /** Stan docelowy => wymagany stan wyjściowy. */
    private const FROM = [
        'paid' => OrderState::Confirmed,
        'preparing' => OrderState::Paid,
        'ready' => OrderState::Preparing,
        'picked_up' => OrderState::Ready,
    ];

    public function __construct(
        private Access $access,
        private Orders $orders,
        private Settings $settings,
        private ?CashflowRecorder $cashflow = null,
    ) {}

    public function handle(User|ShopApiActor $actor, Order $order, OrderState $to, ?string $pickupCode = null): Order
    {
        $from = self::FROM[$to->value] ?? throw ValidationException::withMessages(['order' => 'Nieobsługiwane przejście stanu.']);

        /** @var array<string, mixed> $apiConfig */
        $apiConfig = $this->settings->get(SettingKey::ShopIntegrationApi);
        $maxPickupAttempts = max(1, (int) ($apiConfig['pickup_code_max_attempts'] ?? self::MAX_PICKUP_CODE_ATTEMPTS));

        $pickupCodeError = null;

        $result = DB::transaction(function () use ($actor, $order, $to, $from, $pickupCode, $maxPickupAttempts, &$pickupCodeError): Order {
            $order = $this->orders->lock($order);
            if ($actor instanceof User) {
                $this->access->authorizeMember($actor, $order->shop_id);
            } elseif ($actor->shopId !== $order->shop_id) {
                throw new AuthorizationException('Brak dostępu do tego zamówienia.');
            }

            if ($order->state === $to) {
                return $order;
            }
            $atPickup = $order->payment_mode === PaymentMode::AtPickup;
            if ($atPickup && $to === OrderState::Paid) {
                throw ValidationException::withMessages(['order' => 'W zamówieniu płatnym przy odbiorze zapłata następuje w sklepie przy wydaniu towaru.']);
            }
            if ($order->isInStock() && $to === OrderState::Paid) {
                throw ValidationException::withMessages(['order' => 'Zamówienie „Na stanie” jest oznaczane jako opłacone automatycznie po potwierdzeniu płatności online.']);
            }
            $allowedFrom = $atPickup ? match ($to) {
                OrderState::Preparing => [OrderState::Confirmed],
                OrderState::Ready => [OrderState::Confirmed, OrderState::Preparing],
                default => [$from],
            } : ($order->isInStock() && $to === OrderState::Ready ? [OrderState::Paid, OrderState::Preparing] : [$from]);
            in_array($order->state, $allowedFrom, true)
                || throw ValidationException::withMessages(['order' => "Zamówienie jest w stanie „{$order->state->label()}”, więc nie można przejść do „{$to->label()}”."]);

            $user = $actor instanceof User ? $actor : null;
            $apiActor = $actor instanceof ShopApiActor ? $actor : null;

            if ($to === OrderState::Paid) {
                DB::table('shop_order_payments')->insert([
                    'order_id' => $order->id, 'amount_grosze' => $order->total_grosze, 'confirmed_by' => $user?->id, 'confirmed_at' => now(),
                ]);
            } elseif ($to === OrderState::Ready && $atPickup) {
                $order->pickup_due_at = now()->addHours((int) $this->settings->get(SettingKey::ShopOrderDeadlines)['pickup_hours']);
            } elseif ($to === OrderState::Ready && $order->isInStock()) {
                /** @var array<string, mixed> $policy */
                $policy = $this->settings->get(SettingKey::ShopInStockPolicy);
                $order->pickup_due_at = now()->addHours((int) ($policy['paid_pickup_hours'] ?? 48));
                $order->pickup_code_encrypted = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $order->pickup_code_attempts = 0;
            } elseif ($to === OrderState::PickedUp) {
                if ($order->payment_mode === PaymentMode::Online && $order->pickup_code_encrypted !== null) {
                    if ($order->pickup_code_attempts >= $maxPickupAttempts) {
                        throw ValidationException::withMessages(['pickup_code' => 'Przekroczono limit błędnych prób kodu odbioru. Skontaktuj się z administratorem.']);
                    }
                    $provided = trim((string) $pickupCode);
                    if ($provided === '' || ! hash_equals((string) $order->pickup_code_encrypted, $provided)) {
                        $attempts = $order->pickup_code_attempts + 1;
                        $order->forceFill(['pickup_code_attempts' => $attempts])->save();
                        $remaining = max(0, $maxPickupAttempts - $attempts);
                        $pickupCodeError = $remaining > 0
                            ? "Podany kod odbioru jest nieprawidłowy. Pozostało prób: {$remaining}."
                            : 'Podany kod odbioru jest nieprawidłowy. Weryfikacja kodu została zablokowana.';

                        return $order;
                    }
                }
                $this->orders->resolveReservations($order, 'consumed');
                $order->pickup_due_at = null;
            }
            $this->orders->move($order, $to, $user, null, $apiActor);
            $cashflow = $this->cashflow ?? app(CashflowRecorder::class);
            if ($to === OrderState::Paid) {
                $cashflow->recordOrderPaid($order, $user?->id);
            } elseif ($to === OrderState::PickedUp) {
                if ($order->payment_mode === PaymentMode::Online) {
                    $cashflow->recordOrderPaid($order, $user?->id);
                } else {
                    $cashflow->recordPickupOrderPaid($order, $user?->id);
                }
            }
            $to === OrderState::Ready && $this->orders->notify($order, 'ready');

            return $order;
        });

        if ($pickupCodeError !== null) {
            throw ValidationException::withMessages(['pickup_code' => $pickupCodeError]);
        }

        return $result;
    }
}
