<?php

namespace App\Http\Api;

use App\Domain\Shops\Data\CartLine;
use App\Domain\Shops\Data\CartSuggestion;
use App\Domain\Shops\Data\CartUpsellSuggestions;
use App\Domain\Shops\Data\ReorderResult;
use App\Domain\Shops\Data\SellerProfileData;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\RecordWatch;
use App\Domain\Shops\Models\Review;

/** Formatuje odpowiedzi API v1 dla koszyka, zamówień klienta, opinii i obserwacji rekordów. */
final class MobileShopPayload
{
    public const PRICE_CHANGE_MESSAGE = 'Ceny części pozycji w koszyku uległy zmianie. Zaakceptuj nowe ceny przed wysyłką zamówienia.';

    /** @return array<string, mixed> */
    public static function cartLine(CartLine $line): array
    {
        return [
            'offer_id' => $line->offerId,
            'shop_id' => $line->shopId,
            'shop_name' => $line->shopName,
            'location_id' => $line->locationId,
            'location_name' => $line->locationName,
            'location_address' => $line->locationAddress,
            'area' => $line->area,
            'legacy_id' => $line->legacyId,
            'name' => $line->name,
            'variant' => $line->variant,
            'qty' => $line->qty,
            'price_grosze' => $line->priceGrosze,
            'price_seen_grosze' => $line->priceSeenGrosze,
            'price_changed' => $line->priceGrosze !== $line->priceSeenGrosze,
            'regular_price_grosze' => $line->regularPriceGrosze,
            'line_total_grosze' => $line->total(),
            'free_qty' => $line->freeQty,
            'in_stock' => $line->inStock,
            'shippable' => $line->shippable,
            'issue' => $line->issue,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function sellerProfile(?SellerProfileData $seller): ?array
    {
        if ($seller === null) {
            return null;
        }

        return [
            'shop_id' => $seller->shopId,
            'name' => $seller->name,
            'slug' => $seller->slug,
            'nip' => $seller->nip,
            'address' => $seller->address,
            'contact_email' => $seller->contactEmail,
            'contact_phone' => $seller->contactPhone,
            'return_policy' => $seller->returnPolicy,
            'is_business' => $seller->isBusiness,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function deliveryThreshold(?CartUpsellSuggestions $upsell): ?array
    {
        if ($upsell === null) {
            return null;
        }

        $progressPercent = null;
        if ($upsell->freeDeliveryThresholdGrosze !== null && $upsell->freeDeliveryThresholdGrosze > 0) {
            $progressPercent = min(100, (int) round(($upsell->subtotalGrosze / $upsell->freeDeliveryThresholdGrosze) * 100));
        }

        return [
            'offers_delivery' => $upsell->offersDelivery,
            'subtotal_grosze' => $upsell->subtotalGrosze,
            'free_from_grosze' => $upsell->freeDeliveryThresholdGrosze,
            'missing_grosze' => $upsell->missingGrosze,
            'free_reached' => $upsell->freeDeliveryReached,
            'progress_percent' => $progressPercent,
            'threshold_source' => $upsell->freeDeliverySource,
            'threshold_label' => $upsell->freeDeliveryLabel,
        ];
    }

    /** @return array<string, mixed> */
    public static function upsell(?CartUpsellSuggestions $upsell): array
    {
        if ($upsell === null) {
            return [
                'enabled' => false,
                'suggestions' => [],
            ];
        }

        return [
            'enabled' => $upsell->enabled,
            'suggestions' => array_map(
                static fn (CartSuggestion $item): array => [
                    'offer_id' => $item->offer->id,
                    'shop_id' => $item->offer->shopId,
                    'shop_name' => $item->offer->shopName,
                    'area' => $item->area->value,
                    'legacy_id' => $item->offer->legacyId,
                    'name' => $item->recordName,
                    'variant' => $item->offer->variant,
                    'price_grosze' => $item->offer->priceGrosze,
                    'regular_price_grosze' => $item->offer->regularPriceGrosze,
                    'free_qty' => $item->offer->freeQty,
                    'in_stock' => $item->offer->inStock,
                    'delivery_from_label' => $item->offer->deliveryFromLabel(),
                    'thumbnail_url' => $item->thumbnailUrl,
                ],
                $upsell->suggestions,
            ),
        ];
    }

    public static function visiblePickupCode(Order $order): ?string
    {
        if (
            $order->state === OrderState::Ready
            && $order->payment_mode !== PaymentMode::AtPickup
            && $order->pickup_code_encrypted !== null
            && $order->pickup_code_encrypted !== ''
        ) {
            return $order->pickup_code_encrypted;
        }

        return null;
    }

    public static function canCustomerClose(Order $order): bool
    {
        return in_array($order->state, [OrderState::New, OrderState::AwaitingCustomer], true)
            || ($order->isInStock() && $order->state === OrderState::Confirmed && $order->paid_grosze === 0);
    }

    /** @return array<string, mixed> */
    public static function orderSummary(Order $order): array
    {
        /** @var array<string, mixed>|null $snapshot */
        $snapshot = is_array($order->seller_snapshot) ? $order->seller_snapshot : null;
        $shop = $order->relationLoaded('shop') ? $order->shop : null;
        $location = $order->relationLoaded('location') ? $order->location : null;
        $sellerName = is_string($snapshot['name'] ?? null) ? $snapshot['name'] : ($shop->name ?? '');

        return [
            'id' => (int) $order->id,
            'public_id' => $order->public_id,
            'shop_id' => (int) $order->shop_id,
            'shop_name' => $sellerName,
            'location_id' => (int) $order->location_id,
            'location_name' => $location?->name,
            'location_city' => $location?->city,
            'state' => $order->state->value,
            'state_label' => $order->state->label(),
            'payment_mode' => $order->payment_mode->value,
            'payment_mode_label' => $order->payment_mode->label(),
            'fulfilment_mode' => $order->fulfilment_mode->value,
            'fulfilment_mode_label' => $order->fulfilment_mode->label(),
            'fulfilment_method' => $order->fulfilment_method->value,
            'fulfilment_method_label' => $order->fulfilment_method->label(),
            'total_grosze' => (int) $order->total_grosze,
            'delivery_fee_grosze' => (int) $order->delivery_fee_grosze,
            'shipping_fee_grosze' => (int) $order->shipping_fee_grosze,
            'paid_grosze' => (int) $order->paid_grosze,
            'refunded_grosze' => (int) $order->refunded_grosze,
            'ean13' => $order->ean13,
            'pickup_code' => self::visiblePickupCode($order),
            'can_close' => self::canCustomerClose($order),
            'created_at' => MobileAquariumPayload::isoUtc($order->created_at),
            'decided_at' => MobileAquariumPayload::isoUtc($order->decided_at),
            'pickup_due_at' => MobileAquariumPayload::isoUtc($order->pickup_due_at),
            'finished_at' => MobileAquariumPayload::isoUtc($order->finished_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function orderDetail(
        Order $order,
        bool $canReview,
        ?string $reviewBlockReason,
        ?Review $review,
    ): array {
        /** @var array<string, mixed>|null $snapshot */
        $snapshot = is_array($order->seller_snapshot) ? $order->seller_snapshot : null;
        $shop = $order->shop;
        $location = $order->location;
        $contactVisible = $order->contactVisible();
        $contact = $contactVisible ? $order->contact : null;
        $invoice = $contactVisible ? $order->invoice : null;
        $pickupCode = self::visiblePickupCode($order);

        $items = [];
        foreach ($order->items as $item) {
            /** @var OrderItem $item */
            $effectiveQty = $order->state !== OrderState::AwaitingCustomer && $item->qty_confirmed !== null
                ? (int) $item->qty_confirmed
                : (int) $item->qty;

            $items[] = [
                'id' => (int) $item->id,
                'offer_id' => (int) $item->offer_id,
                'area' => $item->area->value,
                'legacy_id' => $item->legacy_id,
                'name' => $item->name,
                'variant' => $item->variant,
                'price_grosze' => (int) $item->price_grosze,
                'regular_price_grosze' => $item->regular_price_grosze === null ? null : (int) $item->regular_price_grosze,
                'qty' => (int) $item->qty,
                'qty_confirmed' => $item->qty_confirmed === null ? null : (int) $item->qty_confirmed,
                'refunded_qty' => (int) $item->refunded_qty,
                'line_total_grosze' => (int) $item->price_grosze * $effectiveQty,
            ];
        }

        $events = [];
        foreach ($order->events as $event) {
            /** @var OrderEvent $event */
            $events[] = [
                'from_state' => $event->from_state?->value,
                'to_state' => $event->to_state->value,
                'to_state_label' => $event->to_state->label(),
                'occurred_at' => MobileAquariumPayload::isoUtc($event->occurred_at),
            ];
        }

        return [
            ...self::orderSummary($order),
            'note' => $order->note,
            'rejection_code' => $order->rejection_code,
            'rejection_label' => $order->rejection_code === 'inne'
                ? $order->note
                : (is_string($order->rejection_code) ? (Order::REJECTION_CODES[$order->rejection_code] ?? null) : null),
            'adjustment_reason' => $order->adjustment_reason,
            'decision_due_at' => MobileAquariumPayload::isoUtc($order->decision_due_at),
            'customer_due_at' => MobileAquariumPayload::isoUtc($order->customer_due_at),
            'payment_due_at' => MobileAquariumPayload::isoUtc($order->payment_due_at),
            'shipping_method_name' => $order->shipping_method_name,
            'shipping_carrier' => $order->shipping_carrier,
            'tracking_number' => $order->tracking_number,
            'shipped_at' => MobileAquariumPayload::isoUtc($order->shipped_at),
            'pickup' => [
                'ean13' => $order->ean13,
                'pickup_code' => $pickupCode,
                'pickup_due_at' => MobileAquariumPayload::isoUtc($order->pickup_due_at),
                'requires_pickup_code' => $order->payment_mode === PaymentMode::Online && ! $order->isShipping(),
            ],
            'seller' => [
                'name' => is_string($snapshot['name'] ?? null) ? $snapshot['name'] : ($shop->name ?? ''),
                'nip' => is_string($snapshot['nip'] ?? null) ? $snapshot['nip'] : ($shop->nip ?? ''),
                'address' => is_string($snapshot['address'] ?? null) ? $snapshot['address'] : $shop?->address,
                'contact_email' => is_string($snapshot['email'] ?? null) ? $snapshot['email'] : $shop?->contact_email,
                'contact_phone' => is_string($snapshot['phone'] ?? null) ? $snapshot['phone'] : $shop?->contact_phone,
                'return_policy' => is_string($snapshot['return_policy'] ?? null) ? $snapshot['return_policy'] : $shop?->return_policy,
            ],
            'location' => $location === null ? null : [
                'id' => (int) $location->id,
                'name' => $location->name,
                'address' => $location->address,
                'city' => $location->city,
                'opening_hours' => $location->opening_hours,
            ],
            'delivery_address' => ($order->isDelivery() && $contact !== null) ? [
                'formatted' => $contact->formattedDeliveryAddress(),
                'distance_km' => $contact->delivery_distance_km,
            ] : null,
            'shipping_address' => ($order->isShipping() && $contact !== null) ? [
                'recipient_name' => $contact->shipping_recipient_name,
                'formatted' => $contact->formattedShippingAddress(),
                'phone' => $contact->shipping_phone,
            ] : null,
            'invoice' => $invoice === null ? null : [
                'buyer_nip' => $invoice->buyer_nip,
                'company_name' => $invoice->company_name,
                'address' => $invoice->address,
            ],
            'items' => $items,
            'events' => $events,
            'can_accept_adjustment' => $order->state === OrderState::AwaitingCustomer,
            'can_reorder' => $order->state === OrderState::PickedUp,
            'can_review' => $canReview,
            'review_block_reason' => $canReview ? null : $reviewBlockReason,
            'review' => $review === null ? null : self::review($review),
        ];
    }

    /** @return array<string, mixed> */
    public static function review(Review $review): array
    {
        return [
            'id' => (int) $review->id,
            'shop_id' => (int) $review->shop_id,
            'order_id' => $review->order_id === null ? null : (int) $review->order_id,
            'rating' => (int) $review->rating,
            'comment' => $review->comment,
            'created_at' => MobileAquariumPayload::isoUtc($review->created_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function reorderResult(ReorderResult $result): array
    {
        return [
            'added_count' => $result->addedCount,
            'added' => $result->added,
            'price_changes' => $result->priceChanges,
            'unavailable' => $result->unavailable,
            'issues' => $result->issues(),
        ];
    }

    /** @return array<string, mixed> */
    public static function watch(RecordWatch $watch, ?string $name): array
    {
        return [
            'id' => (int) $watch->id,
            'area' => $watch->area->value,
            'legacy_id' => $watch->legacy_id,
            'name' => $name,
            'status' => $watch->notified_at === null ? 'pending' : 'notified',
            'created_at' => MobileAquariumPayload::isoUtc($watch->created_at),
            'notified_at' => MobileAquariumPayload::isoUtc($watch->notified_at),
        ];
    }
}
