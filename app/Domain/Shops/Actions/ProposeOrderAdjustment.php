<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Orders;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ProposeOrderAdjustment
{
    public function __construct(private Access $access, private Orders $orders, private Settings $settings) {}

    /** @param array<int, int> $confirmedQuantities Identyfikator pozycji i proponowana ilość. */
    public function handle(User $actor, Order $order, array $confirmedQuantities, string $reason): Order
    {
        $reason = trim($reason);
        mb_strlen($reason) >= 1 && mb_strlen($reason) <= 255 || throw ValidationException::withMessages(['reason' => 'Podaj powód korekty (do 255 znaków).']);

        return DB::transaction(function () use ($actor, $order, $confirmedQuantities, $reason) {
            $order = $this->orders->lock($order);
            $this->access->authorizeMember($actor, $order->shop_id);

            if ($order->isInStock()) {
                throw ValidationException::withMessages(['order' => 'Zamówienie „Na stanie” jest wiążące i nie pozwala na korektę ilości.']);
            }

            $items = $order->items()->get();
            if ($order->state === OrderState::AwaitingCustomer && count($confirmedQuantities) === $items->count()
                && $items->every(fn (OrderItem $item) => $item->qty_confirmed === ($confirmedQuantities[$item->id] ?? null))) {
                return $order;
            }
            $order->state === OrderState::New || throw ValidationException::withMessages(['order' => 'Korektę ilości można zaproponować tylko dla nowego zamówienia.']);

            count($confirmedQuantities) === $items->count() || throw ValidationException::withMessages(['quantities' => 'Podaj ilość dla każdej pozycji zamówienia.']);
            $rules = $items->mapWithKeys(fn (OrderItem $item) => ["quantities.{$item->id}" => ['required', 'integer:strict', 'min:0', "max:{$item->qty}"]])->all();
            Validator::make(['quantities' => $confirmedQuantities], $rules, [
                'quantities.*' => 'Podaj całkowitą ilość od zera do liczby zamówionych sztuk dla każdej pozycji.',
            ])->validate();

            $total = array_sum($confirmedQuantities);
            $total > 0 && $total < $items->sum('qty') || throw ValidationException::withMessages(['quantities' => 'Zaproponuj co najmniej jedną sztukę i mniej sztuk niż zamówiono.']);

            $this->orders->reserve($order, $actor, $items, $confirmedQuantities);
            $order->adjustment_reason = $reason;
            $order->decision_due_at = null;
            $order->customer_due_at = now()->addHours((int) $this->settings->get(SettingKey::ShopOrderDeadlines)['customer_adjustment_hours']);
            $this->orders->move($order, OrderState::AwaitingCustomer, $actor);
            $this->orders->notify($order, 'adjusted');

            return $order;
        });
    }
}
