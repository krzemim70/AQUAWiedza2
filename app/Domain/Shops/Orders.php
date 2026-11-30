<?php

namespace App\Domain\Shops;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Wspólne klocki operacji na zamówieniu: blokada nagłówka, zmiana stanu z historią, rozliczenie rezerwacji
 * i powiadomienia po zatwierdzeniu transakcji. Kolejność blokad: zamówienie, oferty rosnąco po id, rezerwacje, licznik EAN.
 */
class Orders
{
    public function __construct(private Settings $settings) {}

    /** Blokuje nagłówek zamówienia (wywołać w transakcji). */
    public function lock(Order $order): Order
    {
        return Order::lockForUpdate()->findOrFail($order->id);
    }

    /** Zmienia stan, zapisuje historię (kto, kiedy, dlaczego); stan końcowy ustala termin pseudonimizacji. */
    public function move(Order $order, OrderState $to, ?User $actor, ?string $reason = null): void
    {
        $from = $order->state;
        $order->state = $to;
        $order->version++;
        if ($to === OrderState::Closed) {
            $order->forceFill([
                'decision_due_at' => null, 'customer_due_at' => null,
                'payment_due_at' => null, 'pickup_due_at' => null,
            ]);
        }
        if ($to->isFinal()) {
            $order->finished_at = now();
            $order->pseudonymize_at = now()->addDays((int) $this->settings->get(SettingKey::ShopOrders)['pseudonymize_days']);
        }
        $order->save();

        $this->event($order, $from, $actor, $reason);
    }

    public function event(Order $order, ?OrderState $from, ?User $actor, ?string $reason = null): void
    {
        OrderEvent::create([
            'shop_id' => $order->shop_id, 'order_id' => $order->id, 'order_version' => $order->version, 'from_state' => $from,
            'to_state' => $order->state, 'reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'actor_id' => $actor?->id, 'occurred_at' => now(),
        ]);
    }

    /**
     * Rezerwuje zatwierdzone ilości po zablokowaniu zamówienia i sprawdzeniu mapy pozycji.
     *
     * @param  Collection<int, OrderItem>  $items
     * @param  array<int, int>  $quantities
     */
    public function reserve(Order $order, User $actor, Collection $items, array $quantities): void
    {
        $offers = Offer::whereIn('id', $items->pluck('offer_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $problems = [];
        foreach ($items as $item) {
            $qty = $quantities[$item->id];
            if ($qty === 0) {
                continue;
            }
            $offer = $offers[$item->offer_id];
            $problem = match (true) {
                $offer->state !== OfferState::Published || $offer->valid_from->isFuture() || $offer->valid_to->isPast() => 'oferta nie jest już ważna',
                // Koniec promocji po złożeniu zamówienia nie blokuje rezerwacji.
                $offer->price_grosze !== ($item->regular_price_grosze ?? $item->price_grosze) || $offer->terms_version !== $item->terms_version => 'zmieniły się warunki oferty',
                $offer->free_qty < $qty => "dostępna ilość to {$offer->free_qty}, ".($qty === $item->qty ? "zamówiono {$qty}" : "zaproponowano {$qty}"),
                default => null,
            };
            $problem === null || $problems[] = "{$item->name}: $problem.";
        }
        $problems === [] || throw ValidationException::withMessages(['order' => $problems]);

        foreach ($items->sortBy('offer_id') as $item) {
            $qty = $quantities[$item->id];
            $item->forceFill(['qty_confirmed' => $qty])->save();
            if ($qty === 0) {
                continue;
            }
            $offer = $offers[$item->offer_id];
            $offer->forceFill(['free_qty' => $offer->free_qty - $qty, 'reserved_qty' => $offer->reserved_qty + $qty, 'version' => $offer->version + 1])->save();
            StockMovement::create([
                'shop_id' => $offer->shop_id, 'offer_id' => $offer->id, 'kind' => 'reserve', 'delta_free' => -$qty, 'delta_reserved' => $qty,
                'free_after' => $offer->free_qty, 'reserved_after' => $offer->reserved_qty, 'actor_id' => $actor->id,
                'reason' => "Zamówienie #{$order->id}", 'occurred_at' => now(),
            ]);
            Reservation::create(['order_item_id' => $item->id, 'shop_id' => $offer->shop_id, 'offer_id' => $offer->id, 'qty' => $qty, 'state' => 'held', 'held_at' => now()]);
        }
    }

    /**
     * Zamyka aktywne rezerwacje zamówienia: `released` zwraca sztuki do dostępnych, `consumed` je wydaje.
     * Rezerwacja jest rozliczana tylko w stanie `held`, więc powtórka niczego nie zwraca drugi raz.
     */
    public function resolveReservations(Order $order, string $to): void
    {
        $reservations = Reservation::whereIn('order_item_id', $order->items()->pluck('id'))->where('state', 'held');
        $offers = Offer::whereIn('id', $reservations->pluck('offer_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $held = $reservations->orderBy('offer_id')->lockForUpdate()->get();

        foreach ($held as $reservation) {
            $offer = $offers[$reservation->offer_id];
            $release = $to === 'released';
            $offer->forceFill([
                'free_qty' => $offer->free_qty + ($release ? $reservation->qty : 0),
                'reserved_qty' => $offer->reserved_qty - $reservation->qty,
                'version' => $offer->version + 1,
            ])->save();
            StockMovement::create([
                'shop_id' => $offer->shop_id, 'offer_id' => $offer->id, 'kind' => $release ? 'release' : 'issue',
                'delta_free' => $release ? $reservation->qty : 0, 'delta_reserved' => -$reservation->qty,
                'free_after' => $offer->free_qty, 'reserved_after' => $offer->reserved_qty, 'reason' => "Zamówienie #{$order->id}", 'occurred_at' => now(),
            ]);
            $reservation->forceFill(['state' => $to, 'resolved_at' => now()])->save();
        }
    }

    /** Wiadomość wychodzi dopiero po zatwierdzeniu transakcji (przy rollbacku nie wychodzi wcale). */
    public function notify(Order $order, string $kind): void
    {
        DB::afterCommit(function () use ($order, $kind) {
            $order->refresh();
            $notice = new OrderNotice($order, $kind);
            $recipients = $notice->isForShop()
                ? User::whereIn('id', Member::where('shop_id', $order->shop_id)->pluck('user_id'))->get()
                : ($order->contactVisible() ? collect([$order->customer])->filter() : collect());
            Notification::send($recipients, $notice);
        });
    }
}
