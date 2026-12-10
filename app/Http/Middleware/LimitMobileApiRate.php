<?php

namespace App\Http\Middleware;

use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Limit zapytań mobilnego API per token albo per IP gościa (`requests_per_minute`), a na trasach `:expensive` dodatkowo `guest_expensive_per_minute` z `SettingKey::MobileApi`. */
class LimitMobileApiRate
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next, string $scope = 'default'): Response
    {
        $token = MobileApiContext::optionalToken($request);
        $config = MobileApiContext::config($this->settings);
        $limit = max(1, (int) ($config['requests_per_minute'] ?? 120));
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');

        // Gość: klucz wyłącznie po IP (installation_id jest podawany przez klienta, więc nie nadaje się na klucz limitu).
        $guestHash = hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));
        $key = $token !== null ? 'mobile-api:token:'.(int) $token->getKey() : 'mobile-api:guest:'.$guestHash;

        if ($token === null && $scope === 'expensive') {
            $expensiveLimit = max(1, (int) ($config['guest_expensive_per_minute'] ?? 30));
            $expensiveKey = 'mobile-api:guest-expensive:'.$guestHash;
            if (RateLimiter::tooManyAttempts($expensiveKey, $expensiveLimit)) {
                return $this->tooMany($request, $expensiveKey, $expensiveLimit, $minAppVersion);
            }
            RateLimiter::hit($expensiveKey, 60);
        }

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return $this->tooMany($request, $key, $limit, $minAppVersion);
        }

        RateLimiter::hit($key, 60);
        $remaining = RateLimiter::remaining($key, $limit);

        $response = $next($request);
        if (! $response->headers->has('X-RateLimit-Limit')) {
            $response->headers->set('X-RateLimit-Limit', (string) $limit);
            $response->headers->set('X-RateLimit-Remaining', (string) $remaining);
        }

        return $response;
    }

    private function tooMany(Request $request, string $key, int $limit, string $minAppVersion): Response
    {
        return ApiError::response(
            $request,
            429,
            'rate_limit_exceeded',
            'Przekroczono limit zapytań API. Spróbuj ponownie później.',
            headers: [
                'Retry-After' => (string) max(1, RateLimiter::availableIn($key)),
                'X-RateLimit-Limit' => (string) $limit,
                'X-RateLimit-Remaining' => '0',
                'X-Min-App-Version' => $minAppVersion,
            ],
        );
    }
}
