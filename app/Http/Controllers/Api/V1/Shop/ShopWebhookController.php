<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Domain\Shops\Actions\RotateShopWebhookSecret;
use App\Domain\Shops\Actions\SaveShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopWebhookDelivery;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use App\Http\Api\ShopApiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopWebhookController
{
    public function __construct(
        private SaveShopWebhookEndpoint $saveEndpoint,
        private RotateShopWebhookSecret $rotateSecret,
        private EnqueueShopWebhook $enqueueWebhook,
    ) {}

    public function showEndpoint(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $endpoint = ShopWebhookEndpoint::where('shop_id', $shop->id)->first();

        return new JsonResponse([
            'data' => $endpoint !== null ? $this->serializeEndpoint($endpoint) : null,
        ]);
    }

    public function updateEndpoint(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);

        /** @var array{url: string, events: list<string>, active?: bool} $validated */
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:512'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $result = $this->saveEndpoint->handle(
            actor: $actor,
            shop: $shop,
            url: $validated['url'],
            events: $validated['events'],
            active: (bool) ($validated['active'] ?? true),
        );

        $data = $this->serializeEndpoint($result->endpoint);
        if ($result->plainSecret !== null) {
            $data['signing_secret'] = $result->plainSecret;
        }

        return new JsonResponse(['data' => $data]);
    }

    public function rotateSecret(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);

        $result = $this->rotateSecret->handle($actor, $shop);

        return new JsonResponse([
            'data' => [
                'signing_secret' => $result->newSecret,
                'previous_secret_expires_at' => $result->previousSecretExpiresAt->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ],
        ]);
    }

    public function ping(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);
        $actor = ShopApiContext::actor($request);

        $delivery = $this->enqueueWebhook->ping($actor, $shop);
        $delivery->refresh();

        return new JsonResponse([
            'data' => $this->serializeDelivery($delivery),
        ]);
    }

    public function deliveries(Request $request): JsonResponse
    {
        $shop = ShopApiContext::shop($request);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'cursor' => ['nullable', 'integer', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 50);
        $cursor = isset($validated['cursor']) ? (int) $validated['cursor'] : null;

        $query = ShopWebhookDelivery::query()
            ->where('shop_id', $shop->id)
            ->orderByDesc('id');

        if ($cursor !== null) {
            $query->where('id', '<', $cursor);
        }

        $fetched = $query->limit($perPage + 1)->get();
        $hasMore = $fetched->count() > $perPage;
        $deliveries = $hasMore ? $fetched->slice(0, $perPage)->values() : $fetched->values();
        $last = $deliveries->last();

        return new JsonResponse([
            'data' => $deliveries->map(fn (ShopWebhookDelivery $d): array => $this->serializeDelivery($d))->all(),
            'meta' => [
                'per_page' => $perPage,
                'has_more' => $hasMore,
                'next_cursor' => $hasMore && $last instanceof ShopWebhookDelivery ? $last->id : null,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function serializeEndpoint(ShopWebhookEndpoint $endpoint): array
    {
        return [
            'url' => $endpoint->url,
            'events' => $endpoint->events,
            'active' => $endpoint->active,
            'consecutive_failures' => $endpoint->consecutive_failures,
            'disabled_at' => $endpoint->disabled_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'disabled_reason' => $endpoint->disabled_reason,
            'has_previous_secret' => $endpoint->hasActivePreviousSecret(),
            'previous_secret_expires_at' => $endpoint->hasActivePreviousSecret()
                ? $endpoint->previous_secret_expires_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z')
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function serializeDelivery(ShopWebhookDelivery $delivery): array
    {
        return [
            'delivery_id' => $delivery->public_id,
            'event' => $delivery->event_type,
            'state' => $delivery->state,
            'attempts' => $delivery->attempts,
            'last_http_status' => $delivery->last_http_status,
            'last_error' => $delivery->last_error,
            'next_attempt_at' => $delivery->next_attempt_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'delivered_at' => $delivery->delivered_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'created_at' => $delivery->created_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
