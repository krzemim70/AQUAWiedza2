<?php

namespace App\Http\Middleware;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limit zapytań per sklep (`requests_per_minute` lub `stock_batch_per_minute`) z `SettingKey::ShopIntegrationApi`.
 * Dołącza `X-RateLimit-Limit`, `X-RateLimit-Remaining`, a przy przekroczeniu zwraca HTTP 429 z `Retry-After`.
 */
class LimitShopApiRate
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next, string $bucket = 'default'): Response
    {
        $shop = ShopApiContext::shop($request);

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ShopIntegrationApi);
        $limit = $bucket === 'stock_batch'
            ? max(1, (int) ($config['stock_batch_per_minute'] ?? 30))
            : max(1, (int) ($config['requests_per_minute'] ?? 120));

        $key = "shop-api:{$bucket}:{$shop->id}";

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            throw new ShopApiException(
                429,
                'rate_limit_exceeded',
                'Przekroczono limit zapytań API. Spróbuj ponownie później.',
                headers: [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $limit,
                    'X-RateLimit-Remaining' => '0',
                ],
            );
        }

        RateLimiter::hit($key, 60);
        $remaining = RateLimiter::remaining($key, $limit);

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) $remaining);

        return $response;
    }
}
