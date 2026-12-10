<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Actions\AcceptOrderAdjustment;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\ReorderOrder;
use App\Domain\Shops\Actions\SubmitReview;
use App\Domain\Shops\Data\ReviewData;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Policies\ReviewPolicy;
use App\Http\Api\MobileApiContext;
use App\Http\Api\MobileAquariumPayload;
use App\Http\Api\MobileShopPayload;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerOrderApiController
{
    public function index(
        Request $request,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        $orders = Order::with(['shop', 'location'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->get();

        return new JsonResponse([
            'data' => $orders
                ->map(static fn (Order $order): array => MobileShopPayload::orderSummary($order))
                ->values()
                ->all(),
        ]);
    }

    public function show(
        Request $request,
        int $order,
        ResolveAccess $resolveAccess,
        ReviewPolicy $reviewPolicy,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        $model = $this->findOwnedOrder($user, $order);

        return new JsonResponse([
            'data' => $this->formatOrderDetail($user, $model, $reviewPolicy),
        ]);
    }

    public function close(
        Request $request,
        int $order,
        CloseOrder $closeOrder,
        ResolveAccess $resolveAccess,
        ReviewPolicy $reviewPolicy,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        $model = $this->findOwnedOrder($user, $order);

        /** @var array{reason?: string|null} $validated */
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $defaultReason = $model->state === OrderState::AwaitingCustomer
            ? 'Rezygnacja klienta po propozycji korekty ilości'
            : 'Wycofane przez klienta';
        $reason = isset($validated['reason']) && trim($validated['reason']) !== ''
            ? trim($validated['reason'])
            : $defaultReason;

        $closed = $closeOrder->handle($user, $model, $reason);
        $closed->load(['shop', 'location', 'contact', 'items', 'events', 'invoice', 'refunds']);

        return new JsonResponse([
            'data' => $this->formatOrderDetail($user, $closed, $reviewPolicy),
        ]);
    }

    public function acceptAdjustment(
        Request $request,
        int $order,
        AcceptOrderAdjustment $acceptOrderAdjustment,
        ResolveAccess $resolveAccess,
        ReviewPolicy $reviewPolicy,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        $model = $this->findOwnedOrder($user, $order);

        try {
            $updated = $acceptOrderAdjustment->handle($user, $model);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ShopCart,
                fallbackMessage: $e->getMessage(),
            );
        }

        $updated->load(['shop', 'location', 'contact', 'items', 'events', 'invoice', 'refunds']);

        return new JsonResponse([
            'data' => $this->formatOrderDetail($user, $updated, $reviewPolicy),
        ]);
    }

    public function reorder(
        Request $request,
        int $order,
        ReorderOrder $reorderOrder,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        try {
            $result = $reorderOrder->handle($user, $order);
        } catch (AuthorizationException $e) {
            return MobileAquariumPayload::denyAccess(
                $request,
                $resolveAccess,
                $user,
                Feature::ShopCart,
                fallbackMessage: $e->getMessage(),
            );
        }

        return new JsonResponse([
            'data' => MobileShopPayload::reorderResult($result),
        ]);
    }

    public function review(
        Request $request,
        int $order,
        SubmitReview $submitReview,
        ResolveAccess $resolveAccess,
    ): JsonResponse {
        $user = MobileApiContext::user($request);

        if (! $resolveAccess->handle($user, Feature::ShopCart)->allowed) {
            return MobileAquariumPayload::denyAccess($request, $resolveAccess, $user, Feature::ShopCart);
        }

        $model = $this->findOwnedOrder($user, $order);

        /** @var array{rating: int|string, comment?: string|null} $validated */
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string'],
        ], [
            'rating.required' => 'Wybierz ocenę od 1 do 5.',
            'rating.between' => 'Wybierz ocenę od 1 do 5.',
        ]);

        $review = $submitReview->handle(
            $user,
            $model,
            new ReviewData(
                rating: (int) $validated['rating'],
                comment: $validated['comment'] ?? null,
            ),
        );

        return new JsonResponse([
            'data' => MobileShopPayload::review($review),
        ], 201);
    }

    private function findOwnedOrder(User $user, int $orderId): Order
    {
        return Order::with(['shop', 'location', 'contact', 'items', 'events', 'invoice', 'refunds'])
            ->where('user_id', $user->id)
            ->findOrFail($orderId);
    }

    /** @return array<string, mixed> */
    private function formatOrderDetail(User $user, Order $order, ReviewPolicy $reviewPolicy): array
    {
        $reviewDecision = $reviewPolicy->submit($user, $order);
        $existingReview = Review::where('order_id', $order->id)->first();

        return MobileShopPayload::orderDetail(
            order: $order,
            canReview: $reviewDecision->allowed(),
            reviewBlockReason: $reviewDecision->message(),
            review: $existingReview,
        );
    }
}
