<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Kolejny krok realizacji zależnie od sposobu płatności. Powtórzenie osiągniętego kroku nie ma skutku.
 */
class AdvanceOrder
{
    /** Stan docelowy => wymagany stan wyjściowy. */
    private const FROM = [
        'paid' => OrderState::Confirmed,
        'preparing' => OrderState::Paid,
        'ready' => OrderState::Preparing,
        'picked_up' => OrderState::Ready,
    ];

    public function __construct(private Access $access, private Orders $orders, private Settings $settings) {}

    public function handle(User $actor, Order $order, OrderState $to): Order
    {
        $from = self::FROM[$to->value] ?? throw ValidationException::withMessages(['order' => 'Nieobsługiwane przejście stanu.']);

        return DB::transaction(function () use ($actor, $order, $to, $from) {
            $order = $this->orders->lock($order);
            $this->access->authorizeMember($actor, $order->shop_id);

            if ($order->state === $to) {
                return $order;
            }
            $atPickup = $order->payment_mode === PaymentMode::AtPickup;
            if ($atPickup && $to === OrderState::Paid) {
                throw ValidationException::withMessages(['order' => 'W zamówieniu płatnym przy odbiorze zapłata następuje w sklepie przy wydaniu towaru.']);
            }
            $allowedFrom = $atPickup ? match ($to) {
                OrderState::Preparing => [OrderState::Confirmed],
                OrderState::Ready => [OrderState::Confirmed, OrderState::Preparing],
                default => [$from],
            } : [$from];
            in_array($order->state, $allowedFrom, true)
                || throw ValidationException::withMessages(['order' => "Zamówienie jest w stanie „{$order->state->label()}”, więc nie można przejść do „{$to->label()}”."]);

            if ($to === OrderState::Paid) {
                DB::table('shop_order_payments')->insert([
                    'order_id' => $order->id, 'amount_grosze' => $order->total_grosze, 'confirmed_by' => $actor->id, 'confirmed_at' => now(),
                ]);
            } elseif ($to === OrderState::Ready && $atPickup) {
                $order->pickup_due_at = now()->addHours((int) $this->settings->get(SettingKey::ShopOrderDeadlines)['pickup_hours']);
            } elseif ($to === OrderState::PickedUp) {
                $this->orders->resolveReservations($order, 'consumed');
                $order->pickup_due_at = null;
            }
            $this->orders->move($order, $to, $actor);
            $to === OrderState::Ready && $this->orders->notify($order, 'ready');

            return $order;
        });
    }
}
