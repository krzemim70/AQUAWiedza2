<?php

namespace App\Domain\Shops\Contracts;

use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Models\CityShopAlert;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Models\RecordWatch;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Services\Actions\PseudonymizeServiceRequests;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessage;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountData
{
    public function __construct(
        private PseudonymizeOrders $pseudonymizeOrders,
        private PseudonymizeServiceRequests $pseudonymizeServiceRequests,
    ) {}

    /** @return array{cart: list<\stdClass>, orders: list<array<string, mixed>>, order_messages: list<array<string, mixed>>, service_requests: list<array<string, mixed>>, service_request_messages: list<array<string, mixed>>, record_watches: list<array<string, mixed>>, city_shop_alerts: list<array<string, mixed>>, reviews: list<array<string, mixed>>} */
    public function exportFor(int $userId): array
    {
        $cart = DB::table('shop_cart_items')->where('user_id', $userId)->orderBy('offer_id')
            ->get(['shop_id', 'offer_id', 'qty', 'price_seen_grosze', 'created_at', 'updated_at'])->all();
        $orders = Order::withoutGlobalScopes()->where('user_id', $userId)->orderBy('id')->with([
            'contact:order_id,nick,email,phone,shipping_recipient_name,shipping_street,shipping_postal_code,shipping_city,shipping_phone',
            'invoice:order_id,buyer_nip,company_name,address',
            'items:id,order_id,offer_id,area,legacy_id,name,variant,price_grosze,terms_version,qty,qty_confirmed',
            'events:id,order_id,from_state,to_state,occurred_at',
            'messages:id,order_id,author_role,body,read_at,pseudonymized_at,created_at',
        ])->get()->map(fn (Order $order) => Arr::only($order->toArray(), [
            'id', 'shop_id', 'location_id', 'state', 'payment_mode', 'fulfilment_method',
            'shipping_method_name', 'shipping_fee_grosze', 'shipping_carrier', 'tracking_number', 'shipped_at',
            'total_grosze', 'ean13', 'rejection_code',
            'seller_snapshot', 'created_at', 'decided_at', 'finished_at', 'items', 'events',
        ]) + [
            'contact' => $order->contactVisible() ? $order->contact?->only([
                'nick', 'email', 'phone',
                'shipping_recipient_name', 'shipping_street', 'shipping_postal_code', 'shipping_city', 'shipping_phone',
            ]) : null,
            'invoice' => $order->contactVisible() ? $order->invoice?->only(['buyer_nip', 'company_name', 'address']) : null,
            'messages' => $order->contactVisible()
                ? $order->messages
                    ->filter(static fn (OrderMessage $message): bool => $message->pseudonymized_at === null)
                    ->map(static fn (OrderMessage $message): array => [
                        'id' => $message->id,
                        'author_role' => $message->author_role->value,
                        'body' => $message->body,
                        'read_at' => $message->read_at?->toISOString(),
                        'created_at' => $message->created_at->toISOString(),
                    ])
                    ->values()
                    ->all()
                : [],
        ])->all();

        $orderMessages = OrderMessage::query()
            ->with('order')
            ->where('author_id', $userId)
            ->whereNull('pseudonymized_at')
            ->orderBy('id')
            ->get()
            ->filter(static fn (OrderMessage $message): bool => $message->order->contactVisible())
            ->map(static fn (OrderMessage $message): array => [
                'id' => $message->id,
                'order_id' => $message->order_id,
                'shop_id' => $message->shop_id,
                'author_role' => $message->author_role->value,
                'body' => $message->body,
                'read_at' => $message->read_at?->toISOString(),
                'created_at' => $message->created_at->toISOString(),
            ])
            ->values()
            ->all();

        $serviceRequests = ServiceRequest::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->orderBy('id')
            ->with([
                'contact:request_id,name,email,phone,address',
                'events:id,request_id,from_state,to_state,occurred_at',
                'messages:id,request_id,author_role,body,read_at,pseudonymized_at,created_at',
            ])
            ->get()
            ->map(static fn (ServiceRequest $request): array => Arr::only($request->toArray(), [
                'id', 'public_id', 'service_offer_id', 'shop_id', 'state', 'service_title',
                'price_from_grosze', 'price_to_grosze', 'price_unit', 'service_mode',
                'city', 'preferred_date', 'tank_volume_l', 'created_at', 'decided_at', 'finished_at', 'events',
            ]) + [
                'preferred_time_note' => $request->contactVisible() ? $request->preferred_time_note : null,
                'description' => $request->contactVisible() ? $request->description : null,
                'rejection_reason' => $request->contactVisible() ? $request->rejection_reason : null,
                'cancellation_reason' => $request->contactVisible() ? $request->cancellation_reason : null,
                'contact' => $request->contactVisible() ? $request->contact?->only(['name', 'email', 'phone', 'address']) : null,
                'messages' => $request->contactVisible()
                    ? $request->messages
                        ->filter(static fn (ServiceRequestMessage $message): bool => $message->pseudonymized_at === null)
                        ->map(static fn (ServiceRequestMessage $message): array => [
                            'id' => $message->id,
                            'author_role' => $message->author_role->value,
                            'body' => $message->body,
                            'read_at' => $message->read_at?->toISOString(),
                            'created_at' => $message->created_at->toISOString(),
                        ])
                        ->values()
                        ->all()
                    : [],
            ])
            ->values()
            ->all();

        $serviceRequestMessages = ServiceRequestMessage::query()
            ->with('request')
            ->where('author_id', $userId)
            ->whereNull('pseudonymized_at')
            ->orderBy('id')
            ->get()
            ->filter(static fn (ServiceRequestMessage $message): bool => $message->request->contactVisible())
            ->map(static fn (ServiceRequestMessage $message): array => [
                'id' => $message->id,
                'request_id' => $message->request_id,
                'shop_id' => $message->shop_id,
                'author_role' => $message->author_role->value,
                'body' => $message->body,
                'read_at' => $message->read_at?->toISOString(),
                'created_at' => $message->created_at->toISOString(),
            ])
            ->values()
            ->all();

        $watches = RecordWatch::where('user_id', $userId)->orderBy('id')
            ->get(['area', 'legacy_id', 'created_at', 'notified_at', 'removed_at'])->toArray();

        $cityShopAlerts = CityShopAlert::where('user_id', $userId)->orderBy('id')
            ->get(['city_key', 'city_label', 'created_at'])->toArray();

        $reviews = Review::where('customer_id', $userId)->orderBy('id')
            ->get(['id', 'order_id', 'shop_id', 'rating', 'comment', 'hidden_reason', 'created_at', 'updated_at'])->toArray();

        return [
            'cart' => $cart,
            'orders' => $orders,
            'order_messages' => $orderMessages,
            'service_requests' => $serviceRequests,
            'service_request_messages' => $serviceRequestMessages,
            'record_watches' => $watches,
            'city_shop_alerts' => $cityShopAlerts,
            'reviews' => $reviews,
        ];
    }

    /** Wywołać w transakcji usuwającej konto. Koszyk, członkostwa i obserwacje usuwa klucz obcy. */
    public function eraseFor(int $userId): void
    {
        $shops = Shop::whereIn('id', Member::where('user_id', $userId)->where('role', MemberRole::Owner)->select('shop_id'))
            ->orderBy('id')->lockForUpdate()->get();

        foreach ($shops as $shop) {
            if ($shop->state === ShopState::Active) {
                throw ValidationException::withMessages([
                    'deletion' => "Jesteś jedynym właścicielem aktywnego sklepu „{$shop->name}”. Przed usunięciem konta przekaż własność z pomocą operatora serwisu.",
                ]);
            }
        }

        $orderIds = Order::withoutGlobalScopes()->where('user_id', $userId)->pluck('id');
        if ($orderIds->isNotEmpty()) {
            DB::table('shop_order_invoices')->whereIn('order_id', $orderIds)->delete();
        }
        $this->pseudonymizeOrders->handle($userId);
        OrderMessage::where('author_id', $userId)
            ->where('author_role', OrderMessageAuthor::Customer->value)
            ->update(['body' => null, 'author_id' => null, 'pseudonymized_at' => now()]);
        OrderMessage::where('author_id', $userId)->update(['author_id' => null]);

        $this->pseudonymizeServiceRequests->handle($userId);
        ServiceRequestMessage::where('author_id', $userId)
            ->where('author_role', ServiceRequestMessageAuthor::Customer->value)
            ->update(['body' => null, 'author_id' => null, 'pseudonymized_at' => now()]);
        ServiceRequestMessage::where('author_id', $userId)->update(['author_id' => null]);

        Review::where('customer_id', $userId)->update(['customer_id' => null, 'order_id' => null, 'comment' => null]);
    }
}
