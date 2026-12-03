<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\CancelInStockOrder;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\EvaluateShopInStockStanding;
use App\Domain\Shops\Actions\RejectOrder;
use App\Domain\Shops\Data\CancelInStockOrderData;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\InStockCancelReason;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShopOrderController
{
    public function __construct(
        private ApproveOrder $approveOrder,
        private RejectOrder $rejectOrder,
        private AdvanceOrder $advanceOrder,
        private CancelInStockOrder $cancelInStockOrder,
        private CloseOrder $closeOrder,
        private EvaluateShopInStockStanding $standing,
        private Settings $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'state' => ['nullable', 'string', Rule::in(array_map(static fn (OrderState $s): string => $s->value, OrderState::cases()))],
            'fulfilment_mode' => ['nullable', 'string', Rule::in(array_map(static fn (FulfilmentMode $m): string => $m->value, FulfilmentMode::cases()))],
            'location_id' => ['nullable', 'integer', 'min:1'],
            'updated_since' => ['nullable', 'date'],
            'include_unpaid_in_stock' => ['nullable', 'boolean'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 50);
        $cursor = isset($validated['cursor']) ? (int) $validated['cursor'] : null;
        $includeUnpaidInStock = (bool) ($validated['include_unpaid_in_stock'] ?? false);

        $query = Order::query()
            ->with(['location', 'items', 'contact', 'invoice'])
            ->where('shop_id', $shop->id)
            ->orderBy('id');

        if (! $includeUnpaidInStock) {
            $query->whereNot(static function ($q): void {
                $q->where('fulfilment_mode', FulfilmentMode::InStock->value)
                    ->where('state', OrderState::Confirmed->value)
                    ->where('paid_grosze', 0);
            });
        }

        if ($cursor !== null) {
            $query->where('id', '>', $cursor);
        }
        if (isset($validated['state'])) {
            $query->where('state', (string) $validated['state']);
        }
        if (isset($validated['fulfilment_mode'])) {
            $query->where('fulfilment_mode', (string) $validated['fulfilment_mode']);
        }
        if (isset($validated['location_id'])) {
            $query->where('location_id', (int) $validated['location_id']);
        }
        if (isset($validated['updated_since']) && is_string($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since'])->utc());
        }

        $fetched = $query->limit($perPage + 1)->get();
        $hasMore = $fetched->count() > $perPage;
        $orders = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched->values();

        $offerIds = [];
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $offerIds[] = $item->offer_id;
            }
        }
        $offerIds = array_values(array_unique($offerIds));

        /** @var array<int, string|null> $skuByOffer */
        $skuByOffer = $offerIds === []
            ? []
            : Offer::where('shop_id', $shop->id)->whereIn('id', $offerIds)->pluck('external_sku', 'id')->all();

        $data = $orders->map(fn (Order $order): array => $this->serializeOrder($order, $skuByOffer))->all();
        $lastOrder = $orders->last();

        return new JsonResponse([
            'data' => $data,
            'meta' => [
                'per_page' => $perPage,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $lastOrder instanceof Order ? $lastOrder->id : null,
            ],
        ]);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        $order = $this->findShopOrder($request, $publicId);
        $order->load(['location', 'items', 'contact', 'invoice']);

        $offerIds = $order->items->pluck('offer_id')->unique()->values()->all();
        /** @var array<int, string|null> $skuByOffer */
        $skuByOffer = $offerIds === []
            ? []
            : Offer::where('shop_id', $order->shop_id)->whereIn('id', $offerIds)->pluck('external_sku', 'id')->all();

        return new JsonResponse([
            'data' => $this->serializeOrder($order, $skuByOffer),
        ]);
    }

    public function prepare(Request $request, string $publicId): JsonResponse
    {
        $order = $this->findShopOrder($request, $publicId);
        $actor = ShopApiContext::actor($request);

        try {
            $updated = $this->advanceOrder->handle($actor, $order, OrderState::Preparing);
        } catch (ValidationException $e) {
            throw $this->mapOrderTransitionError($e);
        }

        return new JsonResponse([
            'data' => [
                'public_id' => $updated->public_id,
                'state' => $updated->state->value,
                'order_version' => $updated->version,
            ],
        ]);
    }

    public function ready(Request $request, string $publicId): JsonResponse
    {
        $order = $this->findShopOrder($request, $publicId);
        $actor = ShopApiContext::actor($request);

        try {
            $updated = $this->advanceOrder->handle($actor, $order, OrderState::Ready);
        } catch (ValidationException $e) {
            throw $this->mapOrderTransitionError($e);
        }

        return new JsonResponse([
            'data' => [
                'public_id' => $updated->public_id,
                'state' => $updated->state->value,
                'order_version' => $updated->version,
                'pickup_due_at' => $updated->pickup_due_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'requires_pickup_code' => $updated->payment_mode === PaymentMode::Online && $updated->pickup_code_encrypted !== null,
            ],
        ]);
    }

    public function confirmPickup(Request $request, string $publicId): JsonResponse
    {
        $order = $this->findShopOrder($request, $publicId);
        $actor = ShopApiContext::actor($request);

        /** @var array{pickup_code?: string|null} $validated */
        $validated = $request->validate([
            'pickup_code' => ['nullable', 'string', 'max:16'],
        ]);

        try {
            $updated = $this->advanceOrder->handle(
                $actor,
                $order,
                OrderState::PickedUp,
                isset($validated['pickup_code']) ? (string) $validated['pickup_code'] : null,
            );
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (isset($errors['pickup_code'])) {
                $order->refresh();
                /** @var array<string, mixed> $apiConfig */
                $apiConfig = $this->settings->get(SettingKey::ShopIntegrationApi);
                $maxAttempts = max(1, (int) ($apiConfig['pickup_code_max_attempts'] ?? AdvanceOrder::MAX_PICKUP_CODE_ATTEMPTS));
                $remaining = max(0, $maxAttempts - $order->pickup_code_attempts);
                $locked = $order->pickup_code_attempts >= $maxAttempts;
                $message = (string) ($errors['pickup_code'][0] ?? 'Podany kod odbioru jest nieprawidłowy.');

                throw new ShopApiException(
                    422,
                    $locked ? 'pickup_code_locked' : 'invalid_pickup_code',
                    $message,
                    details: [
                        'pickup_code' => $errors['pickup_code'],
                        'remaining_attempts' => $remaining,
                    ],
                );
            }

            throw $this->mapOrderTransitionError($e);
        }

        return new JsonResponse([
            'data' => [
                'public_id' => $updated->public_id,
                'state' => $updated->state->value,
                'order_version' => $updated->version,
                'picked_up_at' => ($updated->finished_at ?? now())->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
        ]);
    }

    public function cancel(Request $request, string $publicId): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);
        $order = $this->findShopOrder($request, $publicId);

        if (
            $order->isInStock()
            && (
                in_array($order->state, [OrderState::Paid, OrderState::Preparing, OrderState::Ready], true)
                || ($order->state === OrderState::Closed && $order->cancelled_by_shop)
            )
        ) {
            /** @var array<string, mixed> $validated */
            $validated = $request->validate([
                'reason_code' => ['required', 'string', Rule::in(array_keys(InStockCancelReason::options()))],
                'note' => ['nullable', 'string', 'max:255'],
                'disposal_note' => ['nullable', 'string', 'max:255'],
                'loss_quantities' => ['nullable', 'array'],
                'loss_quantities.*' => ['integer', 'min:0'],
            ]);

            $lossQuantities = [];
            if (isset($validated['loss_quantities']) && is_array($validated['loss_quantities'])) {
                foreach ($validated['loss_quantities'] as $itemId => $qty) {
                    $lossQuantities[(int) $itemId] = (int) $qty;
                }
            }

            $reason = InStockCancelReason::from((string) $validated['reason_code']);
            $rawIdempotencyKey = $request->header('Idempotency-Key');
            $idempotencyKey = is_string($rawIdempotencyKey) ? $rawIdempotencyKey : null;

            try {
                $result = $this->cancelInStockOrder->handle(
                    $actor,
                    $order,
                    new CancelInStockOrderData(
                        reason: $reason,
                        note: isset($validated['note']) ? (string) $validated['note'] : null,
                        disposalNote: isset($validated['disposal_note']) ? (string) $validated['disposal_note'] : null,
                        lossQuantities: $lossQuantities,
                        idempotencyKey: $idempotencyKey,
                    ),
                );
            } catch (ValidationException $e) {
                $errors = $e->errors();
                if (isset($errors['order'])) {
                    throw $this->mapOrderTransitionError($e);
                }

                throw $e;
            }

            return new JsonResponse([
                'data' => [
                    'public_id' => $result->order->public_id,
                    'state' => $result->order->state->value,
                    'order_version' => $result->order->version,
                    'refund' => $result->refund !== null ? [
                        'status' => $result->refund->status,
                        'amount_grosze' => $result->refund->amount_grosze,
                    ] : null,
                    'cancellation_standing' => [
                        'window_days' => $result->standing->windowDays,
                        'cancelled_in_stock_count' => $result->standing->cancelledInStockCount,
                        'paid_in_stock_count' => $result->standing->paidInStockCount,
                        'rate_bps' => $result->standing->rateBps,
                        'max_bps' => $result->standing->maxBps,
                        'in_stock_suspended' => $result->standing->suspended,
                    ],
                ],
            ]);
        }

        if ($order->state->isFinal()) {
            throw new ShopApiException(409, 'order_state_conflict', 'Zamówienie jest już zakończone.');
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'reason_code' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:200'],
            'reason' => ['nullable', 'string', 'max:200'],
            'settlement' => ['nullable', 'string', 'max:200'],
        ]);

        $reasonText = trim((string) ($validated['note'] ?? $validated['reason'] ?? ''));
        if ($reasonText === '' && isset($validated['reason_code']) && is_string($validated['reason_code'])) {
            $reasonText = InStockCancelReason::tryFrom($validated['reason_code'])?->label() ?? $validated['reason_code'];
        }
        if ($reasonText === '') {
            throw ValidationException::withMessages(['note' => 'Podaj powód anulowania zamówienia.']);
        }

        try {
            $closed = $this->closeOrder->handle(
                $actor,
                $order,
                $reasonText,
                isset($validated['settlement']) ? (string) $validated['settlement'] : null,
            );
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (isset($errors['order'])) {
                throw $this->mapOrderTransitionError($e);
            }

            throw $e;
        }

        $standing = $this->standing->inspect($shop);

        return new JsonResponse([
            'data' => [
                'public_id' => $closed->public_id,
                'state' => $closed->state->value,
                'order_version' => $closed->version,
                'refund' => null,
                'cancellation_standing' => [
                    'window_days' => $standing->windowDays,
                    'cancelled_in_stock_count' => $standing->cancelledInStockCount,
                    'paid_in_stock_count' => $standing->paidInStockCount,
                    'rate_bps' => $standing->rateBps,
                    'max_bps' => $standing->maxBps,
                    'in_stock_suspended' => $standing->suspended,
                ],
            ],
        ]);
    }

    public function approve(Request $request, string $publicId): JsonResponse
    {
        $order = $this->findShopOrder($request, $publicId);
        $actor = ShopApiContext::actor($request);

        try {
            $updated = $this->approveOrder->handle($actor, $order);
        } catch (ValidationException $e) {
            if ($order->refresh()->state !== OrderState::New) {
                throw $this->mapOrderTransitionError($e);
            }

            throw $e;
        }

        return new JsonResponse([
            'data' => [
                'public_id' => $updated->public_id,
                'ean13' => $updated->ean13,
                'state' => $updated->state->value,
                'order_version' => $updated->version,
            ],
        ]);
    }

    public function reject(Request $request, string $publicId): JsonResponse
    {
        $order = $this->findShopOrder($request, $publicId);
        $actor = ShopApiContext::actor($request);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'code' => ['required_without:reason_code', 'nullable', 'string'],
            'reason_code' => ['required_without:code', 'nullable', 'string'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $code = (string) ($validated['code'] ?? $validated['reason_code'] ?? '');
        $note = isset($validated['note']) ? (string) $validated['note'] : null;

        try {
            $updated = $this->rejectOrder->handle($actor, $order, $code, $note);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if (isset($errors['order'])) {
                throw $this->mapOrderTransitionError($e);
            }

            throw $e;
        }

        return new JsonResponse([
            'data' => [
                'public_id' => $updated->public_id,
                'ean13' => $updated->ean13,
                'state' => $updated->state->value,
                'order_version' => $updated->version,
            ],
        ]);
    }

    private function findShopOrder(Request $request, string $publicId): Order
    {
        $shop = ShopApiContext::shop($request);

        $order = Order::where('shop_id', $shop->id)->where('public_id', $publicId)->first();
        if ($order === null) {
            throw new ShopApiException(404, 'resource_not_found', 'Nie znaleziono wskazanego zamówienia.');
        }

        return $order;
    }

    private function mapOrderTransitionError(ValidationException $e): ShopApiException
    {
        $messages = $e->errors();
        $first = (string) (collect($messages)->flatten()->first() ?? 'Niedozwolone przejście stanu zamówienia.');

        return new ShopApiException(409, 'order_state_conflict', $first, $messages);
    }

    /**
     * Serializacja zamówienia (bez `pickup_code`, z poszanowaniem prywatności nieopłaconych zamówień „Na stanie” i retencji RODO).
     *
     * @param  array<int, string|null>  $skuByOffer
     * @return array<string, mixed>
     */
    private function serializeOrder(Order $order, array $skuByOffer): array
    {
        $unpaidInStock = $order->isInStock()
            && $order->state === OrderState::Confirmed
            && $order->paid_grosze === 0;

        $contactVisible = ! $unpaidInStock && $order->contactVisible();
        $pseudonymized = ! $order->contactVisible();

        $contact = $contactVisible && $order->contact !== null ? [
            'nick' => $order->contact->nick,
            'email' => $order->contact->email,
            'phone' => $order->contact->phone,
        ] : null;

        $invoice = $contactVisible && $order->invoice !== null ? [
            'buyer_nip' => $order->invoice->buyer_nip,
            'company_name' => $order->invoice->company_name,
            'address' => $order->invoice->address,
        ] : null;

        return [
            'public_id' => $order->public_id,
            'ean13' => $order->ean13,
            'order_version' => $order->version,
            'state' => $order->state->value,
            'fulfilment_mode' => $order->fulfilment_mode->value,
            'payment_mode' => $order->payment_mode->value,
            'currency' => 'PLN',
            'total_grosze' => $order->total_grosze,
            'paid_grosze' => $order->paid_grosze,
            'refunded_grosze' => $order->refunded_grosze,
            'commission_bps' => $order->commission_bps,
            'commission_grosze' => $order->commission_grosze,
            'location' => [
                'id' => $order->location->id,
                'name' => $order->location->name,
                'city' => $order->location->city,
                'address' => $order->location->address,
            ],
            'deadlines' => [
                'decision_due_at' => $order->decision_due_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'payment_due_at' => $order->payment_due_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'pickup_due_at' => $order->pickup_due_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
            'requires_pickup_code' => $order->payment_mode === PaymentMode::Online && $order->isInStock(),
            'requires_nip_on_receipt' => $invoice !== null,
            'pseudonymized' => $pseudonymized,
            'contact' => $contact,
            'invoice' => $invoice,
            'items' => $order->items->map(static fn (OrderItem $item): array => [
                'id' => $item->id,
                'offer_id' => $item->offer_id,
                'external_sku' => $skuByOffer[$item->offer_id] ?? null,
                'area' => $item->area->value,
                'legacy_id' => $item->legacy_id,
                'name' => $item->name,
                'variant' => $item->variant,
                'price_grosze' => $item->price_grosze,
                'qty_requested' => $item->qty,
                'qty_confirmed' => $item->qty_confirmed,
                'refunded_qty' => $item->refunded_qty,
            ])->values()->all(),
            'created_at' => $order->created_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'paid_at' => $order->paid_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
