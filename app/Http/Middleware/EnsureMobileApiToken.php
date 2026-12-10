<?php

namespace App\Http\Middleware;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Models\User;
use Closure;
use DateTimeInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uwierzytelnia żądania mobilnego API v1 tokenem Sanctum konta `User` ze zdolnością `mobile:app`,
 * weryfikuje stan konta, e-mail, zgody i wygasanie tokenu oraz aktualizuje `last_used_at` max co 60 s.
 */
class EnsureMobileApiToken
{
    public function __construct(
        private Settings $settings,
        private ResolveAccess $access,
        private AcceptConsents $consents,
    ) {}

    public function handle(Request $request, Closure $next, string $mode = 'require_consents'): Response
    {
        $requestId = ApiError::requestId($request);
        $config = MobileApiContext::config($this->settings);
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');
        $baseHeaders = ['X-Min-App-Version' => $minAppVersion];

        if (! (bool) ($config['enabled'] ?? true)) {
            return ApiError::response(
                $request,
                503,
                'api_disabled',
                'API aplikacji mobilnej jest chwilowo wyłączone.',
                headers: $baseHeaders,
            );
        }

        $rawAuthHeader = $request->header('Authorization');
        $hasAuthHeader = is_string($rawAuthHeader) && trim($rawAuthHeader) !== '';
        if ($mode === 'optional' && ! $hasAuthHeader) {
            $response = $next($request);
            $response->headers->set('X-Request-Id', $requestId);
            $response->headers->set('X-Min-App-Version', $minAppVersion);

            return $response;
        }

        $invalidLimit = max(1, (int) ($config['invalid_auth_per_minute'] ?? 20));
        $ipHash = hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));
        $authLimiterKey = "mobile-api:invalid-auth:{$ipHash}";

        if (RateLimiter::tooManyAttempts($authLimiterKey, $invalidLimit)) {
            $retryAfter = max(1, RateLimiter::availableIn($authLimiterKey));

            return ApiError::response(
                $request,
                429,
                'rate_limit_exceeded',
                'Przekroczono limit nieudanych prób uwierzytelnienia. Spróbuj ponownie później.',
                headers: [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $invalidLimit,
                    'X-RateLimit-Remaining' => '0',
                    'X-Min-App-Version' => $minAppVersion,
                ],
            );
        }

        $bearer = $request->bearerToken();
        if ($mode === 'optional' && (! is_string($bearer) || trim($bearer) === '')) {
            $response = $next($request);
            $response->headers->set('X-Request-Id', $requestId);
            $response->headers->set('X-Min-App-Version', $minAppVersion);

            return $response;
        }

        $token = is_string($bearer) && trim($bearer) !== '' ? PersonalAccessToken::findToken(trim($bearer)) : null;
        $user = $token instanceof PersonalAccessToken ? $token->tokenable : null;

        if (
            ! $token instanceof PersonalAccessToken
            || ! $user instanceof User
            || ! MobileTokenPolicy::isMobileToken($token)
        ) {
            RateLimiter::hit($authLimiterKey, 60);

            return ApiError::response(
                $request,
                401,
                'unauthenticated',
                'Wymagany jest ważny token aplikacji mobilnej.',
                headers: $baseHeaders,
            );
        }

        $now = now();
        if (MobileTokenPolicy::isExpired($token, $config, $now)) {
            $token->delete();
            RateLimiter::hit($authLimiterKey, 60);

            return ApiError::response(
                $request,
                401,
                'token_expired',
                'Sesja urządzenia wygasła. Zaloguj się ponownie.',
                headers: $baseHeaders,
            );
        }

        $loginDecision = $this->access->handle($user, Feature::Login);
        if (! $loginDecision->allowed) {
            return ApiError::response(
                $request,
                403,
                'account_suspended',
                $loginDecision->message ?? 'Konto jest zawieszone. Skontaktuj się z administratorem.',
                headers: $baseHeaders,
            );
        }

        if ((bool) $this->settings->get(SettingKey::EmailVerificationRequired) && ! $user->hasVerifiedEmail()) {
            return ApiError::response(
                $request,
                403,
                'email_unverified',
                'Potwierdź adres e-mail linkiem z wiadomości, aby korzystać z konta.',
                headers: $baseHeaders,
            );
        }

        if ($mode === 'require_consents' && ! $this->consents->current($user)) {
            return ApiError::response(
                $request,
                403,
                'consents_required',
                'Wymagana jest akceptacja aktualnej wersji regulaminu i polityki prywatności.',
                details: [
                    'required_version' => (string) $this->settings->get(SettingKey::ConsentVersion),
                    'documents' => ['terms', 'privacy', 'adult'],
                ],
                headers: $baseHeaders,
            );
        }

        $lastUsedAt = $token->last_used_at instanceof DateTimeInterface
            ? Carbon::instance($token->last_used_at)
            : null;
        if ($lastUsedAt === null || $lastUsedAt->lte($now->copy()->subSeconds(60))) {
            $token->forceFill(['last_used_at' => $now])->save();
        }

        $user->withAccessToken($token);
        $request->setUserResolver(static fn (): User => $user);
        $request->attributes->set(MobileApiContext::ATTR_USER, $user);
        $request->attributes->set(MobileApiContext::ATTR_TOKEN, $token);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Min-App-Version', $minAppVersion);

        return $response;
    }
}
