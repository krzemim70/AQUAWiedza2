<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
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
 * Zamknięcie bez realizacji: klient (przed potwierdzeniem), członek sklepu (każde otwarte) albo administrator (wsparcie).
 * Powód obowiązkowy; po wpływie także rozliczenie poza platformą. Aktywne rezerwacje wracają do dostępnej ilości
 * w tej samej transakcji, dokładnie raz.
 */
class CloseOrder
{
    public function __construct(private Access $access, private Orders $orders) {}

    public function handle(User|ShopApiActor $actor, Order $order, string $reason, ?string $settlement = null): Order
    {
        $reason = trim($reason);
        mb_strlen($reason) >= 1 && mb_strlen($reason) <= 200 || throw ValidationException::withMessages(['reason' => 'Podaj powód zamknięcia (do 200 znaków).']);

        return DB::transaction(function () use ($actor, $order, $reason, $settlement) {
            $order = $this->orders->lock($order);
            if ($actor instanceof User) {
                $customerCanClose = $order->user_id === $actor->id && (
                    in_array($order->state, [OrderState::New, OrderState::AwaitingCustomer], true)
                    || ($order->isInStock() && $order->state === OrderState::Confirmed && $order->paid_grosze === 0)
                );
                $allowed = $actor->is_admin
                    || $this->access->isMember($actor, $order->shop_id)
                    || $customerCanClose;
            } else {
                $allowed = $actor->shopId === $order->shop_id;
            }
            $allowed || throw new AuthorizationException('Nie możesz zamknąć tego zamówienia.');

            if ($order->state === OrderState::Closed) {
                return $order;
            }
            $order->state->isFinal() && throw ValidationException::withMessages(['order' => 'Zamówienie jest już zakończone.']);

            if ($order->isInStock() && in_array($order->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)) {
                throw ValidationException::withMessages([
                    'order' => 'Opłacone zamówienie „Na stanie” należy anulować dedykowaną akcją anulowania z podaniem powodu i automatycznym zwrotem.',
                ]);
            }

            $paid = $order->payment_mode === PaymentMode::Online && in_array($order->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready, OrderState::Shipped], true);
            $paid && trim((string) $settlement) === '' && throw ValidationException::withMessages(['settlement' => 'Wpływ został potwierdzony. Opisz rozliczenie poza platformą (np. zwrot przelewu).']);

            $user = $actor instanceof User ? $actor : null;
            $apiActor = $actor instanceof ShopApiActor ? $actor : null;

            $order->state->holdsReservation() && $this->orders->resolveReservations($order, 'released');
            $order->note = $reason;
            if ($order->isInStock() && $order->paid_grosze === 0) {
                $order->cancelled_by_shop = false;
            }
            $this->orders->move($order, OrderState::Closed, $user, $reason.($paid ? ' | Rozliczenie: '.trim((string) $settlement) : ''), $apiActor);

            return $order;
        });
    }
}
