<?php

namespace App\Http\Middleware;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Http\Api\ApiError;
use App\Http\Api\ShopApiContext;
use App\Http\Api\ShopApiException;
use Closure;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uwierzytelnia żądania `/api/v1/shop/*` tokenem Sanctum przypiętym do encji `Shop`,
 * chroni przed zgadywaniem tokenów, sprawdza stan sklepu i aktualizuje `last_used_at` (max co 60 s).
 */
class EnsureShopApiToken
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = ApiError::requestId($request);

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ShopIntegrationApi);
        if (! (bool) ($config['enabled'] ?? true)) {
            throw new ShopApiException(503, 'api_disabled', 'Publiczne API integracji sklepów jest chwilowo wyłączone.');
        }

        $invalidLimit = max(5, (int) ($config['invalid_auth_per_minute'] ?? 20));
        $ipHash = hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));
        $authLimiterKey = "shop-api:invalid-auth:{$ipHash}";

        if (RateLimiter::tooManyAttempts($authLimiterKey, $invalidLimit)) {
            $retryAfter = max(1, RateLimiter::availableIn($authLimiterKey));

            throw new ShopApiException(
                429,
                'rate_limit_exceeded',
                'Przekroczono limit nieudanych prób uwierzytelnienia. Spróbuj ponownie później.',
                headers: [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $invalidLimit,
                    'X-RateLimit-Remaining' => '0',
                ],
            );
        }

        $bearer = $request->bearerToken();
        $token = is_string($bearer) && trim($bearer) !== '' ? PersonalAccessToken::findToken(trim($bearer)) : null;

        $isExpired = $token instanceof PersonalAccessToken
            && $token->expires_at instanceof DateTimeInterface
            && Carbon::instance($token->expires_at)->isPast();

        if (
            ! $token instanceof PersonalAccessToken
            || $isExpired
            || ! $token->tokenable instanceof Shop
        ) {
            RateLimiter::hit($authLimiterKey, 60);

            throw new ShopApiException(401, 'unauthenticated', 'Wymagany jest ważny token API sklepu.');
        }

        $shop = $token->tokenable;
        $this->assertShopStateAllowsRequest($shop, $request);

        $now = now();
        $lastUsedAt = $token->last_used_at instanceof DateTimeInterface
            ? Carbon::instance($token->last_used_at)
            : null;
        if ($lastUsedAt === null || $lastUsedAt->lt($now->copy()->subSeconds(60))) {
            $token->forceFill(['last_used_at' => $now])->save();
        }

        $shop->withAccessToken($token);
        $actor = new ShopApiActor($shop->id, (int) $token->getKey(), (string) $token->name);

        $request->attributes->set(ShopApiContext::ATTR_SHOP, $shop);
        $request->attributes->set(ShopApiContext::ATTR_TOKEN, $token);
        $request->attributes->set(ShopApiContext::ATTR_ACTOR, $actor);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }

    private function assertShopStateAllowsRequest(Shop $shop, Request $request): void
    {
        if ($shop->state === ShopState::Ended) {
            throw new ShopApiException(403, 'shop_suspended', 'Działalność sklepu została zakończona.');
        }

        if ($shop->state !== ShopState::Suspended) {
            return;
        }

        // Sklep wstrzymany: dozwolony odczyt (GET) oraz obsługa już przyjętych zamówień, bez zapisu stanów i zatwierdzania nowych rezerwacji.
        if ($request->isMethod('GET')) {
            return;
        }

        if ($request->is(
            'api/v1/shop/orders/*/prepare',
            'api/v1/shop/orders/*/ready',
            'api/v1/shop/orders/*/confirm-pickup',
            'api/v1/shop/orders/*/cancel',
        )) {
            return;
        }

        throw new ShopApiException(
            403,
            'shop_suspended',
            'Sklep jest wstrzymany. Zapisy stanów, mapowania oraz zatwierdzanie nowych zamówień są zablokowane.',
        );
    }
}
