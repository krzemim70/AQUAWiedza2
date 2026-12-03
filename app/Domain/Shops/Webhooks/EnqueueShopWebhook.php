<?php

namespace App\Domain\Shops\Webhooks;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Jobs\DeliverShopWebhookJob;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopWebhookDelivery;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopWebhookEvent;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy wpis przesyłki webhooka z minimalnym ładunkiem (RODO — bez danych kontaktowych i NIP kupującego)
 * i planuje jego wysyłkę w kolejce wyłącznie po zatwierdzeniu transakcji (`DB::afterCommit`).
 */
class EnqueueShopWebhook
{
    public function __construct(private ?Access $access = null) {}

    public function forOrderCreated(Order $order): ?ShopWebhookDelivery
    {
        return $this->enqueue(
            shopId: $order->shop_id,
            event: ShopWebhookEvent::OrderCreated,
            data: $this->orderPayloadData($order),
            orderId: $order->id,
            orderVersion: $order->version,
        );
    }

    public function forOrderStateChanged(Order $order, ?OrderState $fromState): ?ShopWebhookDelivery
    {
        $data = $this->orderPayloadData($order);
        $data['from_state'] = $fromState?->value;
        $data['to_state'] = $order->state->value;

        return $this->enqueue(
            shopId: $order->shop_id,
            event: ShopWebhookEvent::OrderStateChanged,
            data: $data,
            orderId: $order->id,
            orderVersion: $order->version,
        );
    }

    public function forInStockStatusChanged(Shop $shop, bool $suspended, ?string $reason = null): ?ShopWebhookDelivery
    {
        return $this->enqueue(
            shopId: $shop->id,
            event: ShopWebhookEvent::InStockStatusChanged,
            data: [
                'in_stock_suspended' => $suspended,
                'reason' => $reason,
                'suspended_at' => $shop->in_stock_suspended_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'restored_at' => $shop->in_stock_restored_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
        );
    }

    public function ping(User|ShopApiActor $actor, Shop $shop): ShopWebhookDelivery
    {
        if ($actor instanceof User) {
            ($this->access ?? app(Access::class))->authorizeOwner($actor, $shop->id);
        } elseif ($actor->shopId !== $shop->id) {
            throw ValidationException::withMessages(['shop' => 'Brak dostępu do tego sklepu.']);
        }

        $endpoint = ShopWebhookEndpoint::where('shop_id', $shop->id)->first();
        if ($endpoint === null) {
            throw ValidationException::withMessages(['endpoint' => 'Najpierw skonfiguruj adres URL endpointu webhooków.']);
        }

        if (! $endpoint->active) {
            throw ValidationException::withMessages(['endpoint' => 'Endpoint webhooków jest wyłączony. Włącz go przed wysłaniem zdarzenia testowego.']);
        }

        $delivery = $this->enqueue(
            shopId: $shop->id,
            event: ShopWebhookEvent::Ping,
            data: [
                'message' => 'Zdarzenie testowe webhooka Aikwarium.',
                'shop_name' => $shop->name,
            ],
        );

        if ($delivery === null) {
            throw ValidationException::withMessages(['endpoint' => 'Nie udało się utworzyć testowej przesyłki webhooka.']);
        }

        return $delivery;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function enqueue(
        int $shopId,
        ShopWebhookEvent $event,
        array $data,
        ?int $orderId = null,
        ?int $orderVersion = null,
    ): ?ShopWebhookDelivery {
        $endpoint = ShopWebhookEndpoint::where('shop_id', $shopId)
            ->where('active', true)
            ->first();

        if ($endpoint === null || ! $endpoint->subscribesTo($event)) {
            return null;
        }

        $now = now();
        $publicId = 'whd_'.Str::ulid()->toBase32();
        $payload = [
            'delivery_id' => $publicId,
            'event' => $event->value,
            'occurred_at' => $now->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'shop_id' => $shopId,
            'data' => $data,
        ];

        try {
            $delivery = ShopWebhookDelivery::create([
                'public_id' => $publicId,
                'shop_id' => $shopId,
                'endpoint_id' => $endpoint->id,
                'event_type' => $event->value,
                'order_id' => $orderId,
                'order_version' => $orderVersion,
                'payload' => $payload,
                'state' => ShopWebhookDelivery::STATE_PENDING,
                'attempts' => 0,
                'next_attempt_at' => $now,
                'created_at' => $now,
            ]);
        } catch (QueryException $e) {
            // Deduplikacja po UQ(shop_id, event_type, order_id, order_version)
            if ($orderId !== null && $orderVersion !== null) {
                $existing = ShopWebhookDelivery::where('shop_id', $shopId)
                    ->where('event_type', $event->value)
                    ->where('order_id', $orderId)
                    ->where('order_version', $orderVersion)
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $e;
        }

        $deliveryId = $delivery->id;
        DB::afterCommit(static fn () => DeliverShopWebhookJob::dispatch($deliveryId));

        return $delivery;
    }

    /**
     * Minimalny ładunek zamówienia bez danych osobowych klienta (RODO).
     *
     * @return array<string, mixed>
     */
    private function orderPayloadData(Order $order): array
    {
        $items = $order->items()->get();
        $offerIds = $items->pluck('offer_id')->unique()->values()->all();
        /** @var array<int, string|null> $skuByOffer */
        $skuByOffer = $offerIds === []
            ? []
            : Offer::whereIn('id', $offerIds)->pluck('external_sku', 'id')->all();

        return [
            'public_id' => $order->public_id,
            'ean13' => $order->ean13,
            'order_version' => $order->version,
            'state' => $order->state->value,
            'fulfilment_mode' => $order->fulfilment_mode->value,
            'payment_mode' => $order->payment_mode->value,
            'location_id' => $order->location_id,
            'total_grosze' => $order->total_grosze,
            'paid_grosze' => $order->paid_grosze,
            'items' => $items->map(static fn (OrderItem $item): array => [
                'offer_id' => $item->offer_id,
                'external_sku' => $skuByOffer[$item->offer_id] ?? null,
                'qty' => $item->qty,
                'qty_confirmed' => $item->qty_confirmed,
                'price_grosze' => $item->price_grosze,
            ])->values()->all(),
        ];
    }
}
