<?php

namespace App\Http\Middleware;

use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/** Limit zapytań mobilnego API per token (`requests_per_minute` z `SettingKey::MobileApi`). */
class LimitMobileApiRate
{
    public function __construct(private Settings $settings) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = MobileApiContext::optionalToken($request);
        $config = MobileApiContext::config($this->settings);
        $limit = max(1, (int) ($config['requests_per_minute'] ?? 120));
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');

        if ($token !== null) {
            $key = 'mobile-api:token:'.(int) $token->getKey();
        } else {
            $rawGuest = $request->input('installation_id');
            $guestIdentifier = is_string($rawGuest) && trim($rawGuest) !== ''
                ? trim($rawGuest)
                : (string) ($request->ip() ?? 'unknown');
            $key = 'mobile-api:guest:'.hash_hmac('sha256', $guestIdentifier, (string) config('app.key'));
        }

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            return ApiError::response(
                $request,
                429,
                'rate_limit_exceeded',
                'Przekroczono limit zapytań API. Spróbuj ponownie później.',
                headers: [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $limit,
                    'X-RateLimit-Remaining' => '0',
                    'X-Min-App-Version' => $minAppVersion,
                ],
            );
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
}
