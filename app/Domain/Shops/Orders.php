<?php

namespace App\Domain\Shops;

use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Backoffice\FefoAllocator;
use App\Domain\Shops\Data\FefoBatch;
use App\Domain\Shops\Data\PickedUpOrderItem;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Events\OrderPickedUp;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Wspólne klocki operacji na zamówieniu: blokada nagłówka, zmiana stanu z historią, rozliczenie rezerwacji
 * i powiadomienia po zatwierdzeniu transakcji.
 * Kolejność blokad: zamówienie, pozycje magazynowe rosnąco po id, oferty rosnąco po id, rezerwacje rosnąco po id, licznik EAN.
 */
class Orders
{
    public function __construct(
        private Settings $settings,
        private ?EnqueueShopWebhook $webhooks = null,
    ) {}

    /** Blokuje nagłówek zamówienia (wywołać w transakcji). */
    public function lock(Order $order): Order
    {
        return Order::lockForUpdate()->findOrFail($order->id);
    }

    /** Zmienia stan, zapisuje historię (kto, kiedy, dlaczego); stan końcowy ustala termin pseudonimizacji. */
    public function move(Order $order, OrderState $to, ?User $actor, ?string $reason = null, ?ShopApiActor $apiActor = null): void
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

        $eventReason = $reason;
        if ($apiActor !== null) {
            $suffix = "[{$apiActor->auditLabel()}]";
            $eventReason = $eventReason !== null && $eventReason !== '' ? "{$eventReason} {$suffix}" : $suffix;

            activity()
                ->performedOn($order)
                ->withProperties([
                    'shop_id' => $order->shop_id,
                    'token_id' => $apiActor->tokenId,
                    'token_name' => $apiActor->tokenName,
                    'from_state' => $from->value,
                    'to_state' => $to->value,
                    'order_version' => $order->version,
                ])
                ->log('Zmiana stanu zamówienia przez API sklepu.');
        }

        $this->event($order, $from, $actor, $eventReason);

        $skipUnpaidInStockWebhook = $order->isInStock()
            && $from === OrderState::Confirmed
            && $to === OrderState::Closed
            && $order->paid_grosze === 0;

        if (! $skipUnpaidInStockWebhook) {
            ($this->webhooks ?? app(EnqueueShopWebhook::class))->forOrderStateChanged($order, $from);
        }

        if ($to === OrderState::PickedUp && $from !== OrderState::PickedUp && $order->user_id !== null) {
            $this->dispatchPickedUpEvent($order);
        }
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
     * Porządek blokad: `Order` → `StockItem` (rosnąco po id) → `Offer` (rosnąco po id).
     *
     * @param  Collection<int, OrderItem>  $items
     * @param  array<int, int>  $quantities
     */
    public function reserve(Order $order, ?User $actor, Collection $items, array $quantities, ?ShopApiActor $apiActor = null): void
    {
        $offerIds = $items->pluck('offer_id')->unique()->sort()->values()->all();
        $stockItemIds = Offer::whereIn('id', $offerIds)
            ->whereNotNull('stock_item_id')
            ->pluck('stock_item_id')
            ->unique()
            ->sort()
            ->values()
            ->all();
        /** @var array<int, StockItem> $stockItems */
        $stockItems = $stockItemIds === []
            ? []
            : StockItem::whereIn('id', $stockItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();
        $offers = Offer::whereIn('id', $offerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($offers as $offer) {
            if ($offer->stock_item_id !== null && ! isset($stockItems[$offer->stock_item_id])) {
                throw ValidationException::withMessages(['order' => 'Powiązanie oferty z magazynem zmieniło się w trakcie rezerwacji. Spróbuj ponownie.']);
            }
        }

        $problems = [];
        foreach ($items as $item) {
            $qty = $quantities[$item->id];
            if ($qty === 0) {
                continue;
            }
            $offer = $offers[$item->offer_id];
            $stockItem = $offer->stock_item_id !== null ? $stockItems[$offer->stock_item_id] : null;
            $availableQty = $stockItem !== null ? min($offer->free_qty, $stockItem->sellable_qty) : $offer->free_qty;
            $problem = match (true) {
                $offer->state !== OfferState::Published || $offer->valid_from->isFuture() || $offer->valid_to->isPast() => 'oferta nie jest już ważna',
                // Koniec promocji po złożeniu zamówienia nie blokuje rezerwacji.
                $offer->price_grosze !== ($item->regular_price_grosze ?? $item->price_grosze) || $offer->terms_version !== $item->terms_version => 'zmieniły się warunki oferty',
                $availableQty < $qty => "dostępna ilość to {$availableQty}, ".($qty === $item->qty ? "zamówiono {$qty}" : "zaproponowano {$qty}"),
                default => null,
            };
            $problem === null || $problems[] = "{$item->name}: $problem.";
        }
        $problems === [] || throw ValidationException::withMessages(['order' => $problems]);

        $now = now();
        foreach ($items->sortBy('offer_id') as $item) {
            $qty = $quantities[$item->id];
            $item->forceFill(['qty_confirmed' => $qty])->save();
            if ($qty === 0) {
                continue;
            }
            $offer = $offers[$item->offer_id];
            $stockItem = $offer->stock_item_id !== null ? $stockItems[$offer->stock_item_id] : null;
            if ($stockItem !== null) {
                $stockItem->forceFill([
                    'sellable_qty' => $stockItem->sellable_qty - $qty,
                    'reserved_qty' => $stockItem->reserved_qty + $qty,
                    'version' => $stockItem->version + 1,
                ])->save();
                $offer->forceFill([
                    'free_qty' => $stockItem->sellable_qty,
                    'reserved_qty' => $stockItem->reserved_qty,
                    'stock_synced_at' => $now,
                    'version' => $offer->version + 1,
                ])->save();
            } else {
                $offer->forceFill(['free_qty' => $offer->free_qty - $qty, 'reserved_qty' => $offer->reserved_qty + $qty, 'version' => $offer->version + 1])->save();
            }
            StockMovement::create([
                'shop_id' => $offer->shop_id, 'offer_id' => $offer->id, 'stock_item_id' => $stockItem?->id,
                'kind' => 'reserve', 'delta_free' => -$qty, 'delta_reserved' => $qty, 'delta_quarantine' => 0,
                'free_after' => $offer->free_qty, 'reserved_after' => $offer->reserved_qty, 'quarantine_after' => $stockItem?->quarantine_qty,
                'actor_id' => $actor?->id,
                'reason' => "Zamówienie #{$order->id}".($apiActor !== null ? " ({$apiActor->auditLabel()})" : ''),
                'occurred_at' => $now,
            ]);
            Reservation::create(['order_item_id' => $item->id, 'shop_id' => $offer->shop_id, 'offer_id' => $offer->id, 'qty' => $qty, 'state' => 'held', 'held_at' => $now]);
        }
    }

    /**
     * Zamyka aktywne rezerwacje zamówienia: `released` zwraca sztuki do dostępnych, `consumed` je wydaje i rozlicza partie FEFO.
     * Rezerwacja jest rozliczana tylko w stanie `held`, więc powtórka niczego nie zwraca drugi raz.
     * Porządek blokad: `Order` → `StockItem` (rosnąco po id) → `StockBatch` (rosnąco po id) → `Offer` (rosnąco po id) → `Reservation` (rosnąco po id).
     */
    public function resolveReservations(Order $order, string $to): void
    {
        $orderItemIds = $order->items()->pluck('id')->all();
        if ($orderItemIds === []) {
            return;
        }

        $offerIds = Reservation::whereIn('order_item_id', $orderItemIds)
            ->where('state', 'held')
            ->pluck('offer_id')
            ->unique()
            ->sort()
            ->values()
            ->all();
        if ($offerIds === []) {
            return;
        }

        $stockItemIds = Offer::whereIn('id', $offerIds)
            ->whereNotNull('stock_item_id')
            ->pluck('stock_item_id')
            ->unique()
            ->sort()
            ->values()
            ->all();
        /** @var array<int, StockItem> $stockItems */
        $stockItems = $stockItemIds === []
            ? []
            : StockItem::whereIn('id', $stockItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')->all();

        /** @var array<int, list<StockBatch>> $batchesByItem */
        $batchesByItem = [];
        if ($to === 'consumed' && $stockItemIds !== []) {
            foreach (StockBatch::whereIn('stock_item_id', $stockItemIds)
                ->where('remaining_sellable_qty', '>', 0)
                ->orderBy('id')
                ->lockForUpdate()
                ->get() as $batch) {
                $batchesByItem[$batch->stock_item_id][] = $batch;
            }
        }

        $offers = Offer::whereIn('id', $offerIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $held = Reservation::whereIn('order_item_id', $orderItemIds)->where('state', 'held')->orderBy('id')->lockForUpdate()->get();

        $now = now();
        foreach ($held as $reservation) {
            $offer = $offers[$reservation->offer_id];
            $stockItem = $offer->stock_item_id !== null ? ($stockItems[$offer->stock_item_id] ?? null) : null;
            $release = $to === 'released';
            if ($stockItem !== null) {
                if ($to === 'consumed' && isset($batchesByItem[$stockItem->id])) {
                    $batchesById = [];
                    $fefoBatches = [];
                    foreach ($batchesByItem[$stockItem->id] as $batch) {
                        $batchesById[$batch->id] = $batch;
                        $fefoBatches[] = FefoBatch::fromStockBatch($batch);
                    }

                    $plan = FefoAllocator::allocate($fefoBatches, $reservation->qty, 'sellable', includeExpired: true);
                    foreach ($plan['allocations'] as $allocation) {
                        $batch = $allocation['batch_id'] !== null ? ($batchesById[$allocation['batch_id']] ?? null) : null;
                        if ($batch === null) {
                            continue;
                        }
                        $batch->forceFill([
                            'remaining_sellable_qty' => $batch->remaining_sellable_qty - $allocation['qty'],
                        ])->save();
                    }
                }
                $stockItem->forceFill([
                    'sellable_qty' => $stockItem->sellable_qty + ($release ? $reservation->qty : 0),
                    'reserved_qty' => max(0, $stockItem->reserved_qty - $reservation->qty),
                    'version' => $stockItem->version + 1,
                ])->save();
                $offer->forceFill([
                    'free_qty' => $stockItem->sellable_qty,
                    'reserved_qty' => $stockItem->reserved_qty,
                    'stock_synced_at' => $now,
                    'version' => $offer->version + 1,
                ])->save();
            } else {
                $offer->forceFill([
                    'free_qty' => $offer->free_qty + ($release ? $reservation->qty : 0),
                    'reserved_qty' => $offer->reserved_qty - $reservation->qty,
                    'version' => $offer->version + 1,
                ])->save();
            }
            StockMovement::create([
                'shop_id' => $offer->shop_id, 'offer_id' => $offer->id, 'stock_item_id' => $stockItem?->id,
                'kind' => $release ? 'release' : 'issue',
                'delta_free' => $release ? $reservation->qty : 0, 'delta_reserved' => -$reservation->qty, 'delta_quarantine' => 0,
                'free_after' => $offer->free_qty, 'reserved_after' => $offer->reserved_qty, 'quarantine_after' => $stockItem?->quarantine_qty,
                'reason' => "Zamówienie #{$order->id}", 'occurred_at' => $now,
            ]);
            $reservation->forceFill(['state' => $to, 'resolved_at' => $now])->save();
        }
    }

    /** Wiadomość wychodzi dopiero po zatwierdzeniu transakcji (przy rollbacku nie wychodzi wcale). */
    public function notify(Order $order, string $kind): void
    {
        DB::afterCommit(function () use ($order, $kind) {
            $order->refresh();
            $notice = new OrderNotice($order, $kind);
            /** @var list<User> $recipients */
            $recipients = $notice->isForShop()
                ? User::whereIn('id', Member::where('shop_id', $order->shop_id)->pluck('user_id'))->get()->all()
                : ($order->contactVisible() && $order->customer instanceof User ? [$order->customer] : []);

            $gate = app(NotificationGate::class);
            foreach ($recipients as $recipient) {
                $gate->send($recipient, $notice, Topic::Orders, urgent: $notice->isUrgent());
            }
        });
    }

    private function dispatchPickedUpEvent(Order $order): void
    {
        if ($order->user_id === null) {
            return;
        }

        $order->loadMissing(['shop', 'items']);
        if ($order->items->isEmpty()) {
            return;
        }

        $offerIds = $order->items->pluck('offer_id')->unique()->values()->all();
        /** @var array<int, string|null> $eanByOffer */
        $eanByOffer = $offerIds === []
            ? []
            : Offer::whereIn('id', $offerIds)->pluck('ean', 'id')->all();

        /** @var list<PickedUpOrderItem> $items */
        $items = [];
        foreach ($order->items as $item) {
            $effectiveQty = max(0, ($item->qty_confirmed ?? $item->qty) - $item->refunded_qty);
            if ($effectiveQty <= 0) {
                continue;
            }

            $rawEan = $eanByOffer[$item->offer_id] ?? null;
            $items[] = new PickedUpOrderItem(
                orderItemId: (int) $item->id,
                offerId: (int) $item->offer_id,
                area: $item->area,
                legacyId: (string) $item->legacy_id,
                name: (string) $item->name,
                variant: (string) $item->variant,
                ean: is_string($rawEan) && trim($rawEan) !== '' ? trim($rawEan) : null,
                qty: $effectiveQty,
                priceGrosze: (int) $item->price_grosze,
            );
        }

        if ($items === []) {
            return;
        }

        $pickedUpAt = CarbonImmutable::instance($order->finished_at ?? now())->utc();
        OrderPickedUp::dispatch(
            orderId: (int) $order->id,
            userId: (int) $order->user_id,
            shopId: (int) $order->shop_id,
            shopName: (string) ($order->shop->name ?? ''),
            pickedUpAt: $pickedUpAt,
            items: $items,
        );
    }
}
