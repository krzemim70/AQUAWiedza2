<?php

namespace App\Domain\Shops\Jobs;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopWebhookDelivery;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Notifications\WebhookEndpointDisabledNotice;
use App\Domain\Shops\Webhooks\WebhookSigner;
use App\Domain\Shops\Webhooks\WebhookUrlValidator;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use JsonException;
use Throwable;

/**
 * Wysyłka pojedynczej przesyłki webhooka do sklepu z podpisem HMAC-SHA256,
 * ponowną ochroną SSRF przed połączeniem, harmonogramem ponowień i wyłącznikiem awaryjnym.
 */
class DeliverShopWebhookJob implements ShouldQueue, ShouldQueueAfterCommit
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $deliveryId) {}

    public function handle(Settings $settings, WebhookUrlValidator $urlValidator): void
    {
        $delivery = ShopWebhookDelivery::with(['endpoint', 'shop'])->find($this->deliveryId);
        if ($delivery === null) {
            return;
        }

        if (in_array($delivery->state, [ShopWebhookDelivery::STATE_DELIVERED, ShopWebhookDelivery::STATE_EXHAUSTED], true)) {
            return;
        }

        $endpoint = $delivery->endpoint;
        if ($endpoint === null || ! $endpoint->active) {
            return;
        }

        /** @var array<string, mixed> $config */
        $config = $settings->get(SettingKey::ShopIntegrationApi);
        $timeoutSeconds = max(2, (int) ($config['webhook_timeout_seconds'] ?? 5));
        /** @var list<int> $backoffSeconds */
        $backoffSeconds = array_values(array_map('intval', is_array($config['webhook_backoff_seconds'] ?? null)
            ? $config['webhook_backoff_seconds']
            : [60, 300, 1800, 7200, 28800]));
        $circuitBreakerLimit = max(3, (int) ($config['webhook_circuit_breaker_failures'] ?? 20));

        // Ochrona przed DNS rebinding / SSRF bezpośrednio przed nawiązaniem połączenia
        $ssrfError = $urlValidator->failureReason($endpoint->url);
        if ($ssrfError !== null) {
            $this->recordFailure($delivery, $endpoint, null, $ssrfError, $backoffSeconds, $circuitBreakerLimit);

            return;
        }

        try {
            $rawBody = json_encode($delivery->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->recordFailure($delivery, $endpoint, null, 'Błąd serializacji ładunku JSON: '.$e->getMessage(), $backoffSeconds, $circuitBreakerLimit);

            return;
        }

        $now = now();
        $timestamp = $now->getTimestamp();
        $previousSecret = $endpoint->hasActivePreviousSecret() ? $endpoint->previous_secret_encrypted : null;
        $signature = WebhookSigner::sign($timestamp, $rawBody, $endpoint->signing_secret_encrypted, $previousSecret);

        $httpStatus = null;
        $errorMessage = null;

        try {
            $response = Http::withoutRedirecting()
                ->timeout($timeoutSeconds)
                ->withHeaders([
                    'X-Aikwarium-Event' => $delivery->event_type,
                    'X-Aikwarium-Delivery-Id' => $delivery->public_id,
                    'X-Aikwarium-Timestamp' => (string) $timestamp,
                    'X-Aikwarium-Signature' => $signature,
                ])
                ->withBody($rawBody, 'application/json; charset=utf-8')
                ->post($endpoint->url);

            $httpStatus = $response->status();
            if ($httpStatus >= 200 && $httpStatus <= 299) {
                $this->recordSuccess($delivery, $endpoint, $httpStatus);

                return;
            }

            $errorMessage = $httpStatus >= 300 && $httpStatus <= 399
                ? "Odrzucono przekierowanie HTTP {$httpStatus}."
                : "Serwer sklepu zwrócił kod HTTP {$httpStatus}.";
        } catch (ConnectionException $e) {
            $errorMessage = 'Błąd połączenia lub przekroczenie limitu czasu: '.$e->getMessage();
        } catch (Throwable $e) {
            $errorMessage = 'Nieoczekiwany błąd wysyłki webhooka: '.$e->getMessage();
        }

        $this->recordFailure($delivery, $endpoint, $httpStatus, $errorMessage, $backoffSeconds, $circuitBreakerLimit);
    }

    private function recordSuccess(ShopWebhookDelivery $delivery, ShopWebhookEndpoint $endpoint, int $httpStatus): void
    {
        DB::transaction(function () use ($delivery, $endpoint, $httpStatus): void {
            $lockedEndpoint = ShopWebhookEndpoint::lockForUpdate()->find($endpoint->id);
            $lockedDelivery = ShopWebhookDelivery::lockForUpdate()->find($delivery->id);
            if ($lockedDelivery === null) {
                return;
            }

            $now = now();
            $lockedDelivery->forceFill([
                'state' => ShopWebhookDelivery::STATE_DELIVERED,
                'attempts' => $lockedDelivery->attempts + 1,
                'last_http_status' => $httpStatus,
                'last_error' => null,
                'next_attempt_at' => null,
                'delivered_at' => $now,
            ])->save();

            if ($lockedEndpoint !== null && $lockedEndpoint->consecutive_failures > 0) {
                $lockedEndpoint->forceFill(['consecutive_failures' => 0])->save();
            }
        });
    }

    /**
     * @param  list<int>  $backoffSeconds
     */
    private function recordFailure(
        ShopWebhookDelivery $delivery,
        ShopWebhookEndpoint $endpoint,
        ?int $httpStatus,
        string $errorMessage,
        array $backoffSeconds,
        int $circuitBreakerLimit,
    ): void {
        $trimmedError = mb_substr($errorMessage, 0, 255);

        /** @var array{retry_delay: int|null, disabled_shop: Shop|null, disabled_url: string, failures: int} $outcome */
        $outcome = DB::transaction(function () use ($delivery, $endpoint, $httpStatus, $trimmedError, $backoffSeconds, $circuitBreakerLimit): array {
            $lockedEndpoint = ShopWebhookEndpoint::lockForUpdate()->find($endpoint->id);
            $lockedDelivery = ShopWebhookDelivery::lockForUpdate()->find($delivery->id);
            if ($lockedDelivery === null) {
                return ['retry_delay' => null, 'disabled_shop' => null, 'disabled_url' => $endpoint->url, 'failures' => 0];
            }

            $now = now();
            $attempts = $lockedDelivery->attempts + 1;
            $retryIndex = $attempts - 1;
            $retryDelay = $backoffSeconds[$retryIndex] ?? null;
            $disabledShop = null;
            $failures = 0;
            $endpointStillActive = false;

            if ($lockedEndpoint !== null) {
                $failures = $lockedEndpoint->consecutive_failures + 1;
                $updates = ['consecutive_failures' => $failures];

                if ($lockedEndpoint->active && $failures >= $circuitBreakerLimit) {
                    $updates['active'] = false;
                    $updates['disabled_at'] = $now;
                    $updates['disabled_reason'] = mb_substr(
                        "Automatycznie wyłączono po {$failures} kolejnych błędach: {$trimmedError}",
                        0,
                        255,
                    );
                    $disabledShop = Shop::find($lockedEndpoint->shop_id);
                }

                $lockedEndpoint->forceFill($updates)->save();
                $endpointStillActive = (bool) $lockedEndpoint->active;
            }

            $willRetry = $retryDelay !== null && $endpointStillActive;

            $lockedDelivery->forceFill([
                'state' => $willRetry ? ShopWebhookDelivery::STATE_FAILED : ShopWebhookDelivery::STATE_EXHAUSTED,
                'attempts' => $attempts,
                'last_http_status' => $httpStatus,
                'last_error' => $trimmedError,
                'next_attempt_at' => $willRetry ? $now->copy()->addSeconds($retryDelay) : null,
            ])->save();

            if ($disabledShop !== null) {
                activity()
                    ->performedOn($disabledShop)
                    ->withProperties([
                        'endpoint_id' => $endpoint->id,
                        'url' => $endpoint->url,
                        'consecutive_failures' => $failures,
                        'last_error' => $trimmedError,
                    ])
                    ->log('Wyłącznik awaryjny wyłączył endpoint webhooków sklepu.');
            }

            return [
                'retry_delay' => $willRetry ? $retryDelay : null,
                'disabled_shop' => $disabledShop,
                'disabled_url' => $endpoint->url,
                'failures' => $failures,
            ];
        });

        if ($outcome['retry_delay'] !== null) {
            self::dispatch($delivery->id)->delay($outcome['retry_delay']);
        }

        if ($outcome['disabled_shop'] instanceof Shop) {
            $shop = $outcome['disabled_shop'];
            $notice = new WebhookEndpointDisabledNotice(
                shop: $shop,
                endpointUrl: $outcome['disabled_url'],
                consecutiveFailures: $outcome['failures'],
                reason: $trimmedError,
            );

            $ownerIds = Member::where('shop_id', $shop->id)
                ->where('role', MemberRole::Owner->value)
                ->pluck('user_id');
            $owners = User::whereIn('id', $ownerIds)->get();
            if ($owners->isNotEmpty()) {
                Notification::send($owners, $notice);
            }
        }
    }
}
