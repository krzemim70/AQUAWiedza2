<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Actions\ListMobileDevices;
use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Actions\RevokeAllMobileDevices;
use App\Domain\IdentityAccess\Actions\RevokeMobileDevice;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Data\MobileDeviceData;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Api\ApiError;
use App\Http\Api\MobileApiContext;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;

class AuthController
{
    public function __construct(private Settings $settings) {}

    public function login(
        Request $request,
        ResolveAccess $access,
        AcceptConsents $consents,
        IssueMobileToken $issueToken,
    ): JsonResponse {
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

        /** @var array{email: string, password: string, device_name: string} $validated */
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $normalizedEmail = mb_strtolower(trim($validated['email']));
        $appKey = (string) config('app.key');
        $ipKey = 'mobile-api:login:ip:'.hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), $appKey);
        $emailKey = 'mobile-api:login:email:'.hash_hmac('sha256', $normalizedEmail, $appKey);

        $ipLimit = max(1, (int) ($config['login_per_ip_per_minute'] ?? 20));
        $emailLimit = max(1, (int) ($config['login_per_email_per_minute'] ?? 5));

        if (RateLimiter::tooManyAttempts($ipKey, $ipLimit)) {
            return $this->rateLimited($request, $ipKey, $ipLimit, $minAppVersion);
        }

        if (RateLimiter::tooManyAttempts($emailKey, $emailLimit)) {
            return $this->rateLimited($request, $emailKey, $emailLimit, $minAppVersion);
        }

        RateLimiter::hit($ipKey, 60);
        RateLimiter::hit($emailKey, 60);

        $user = User::where('email', $normalizedEmail)->first();
        $password = $validated['password'];

        if (! $user instanceof User || ! Hash::check($password, $user->password)) {
            return ApiError::response(
                $request,
                401,
                'invalid_credentials',
                'Nieprawidłowy e-mail lub hasło.',
                headers: $baseHeaders,
            );
        }

        if ((bool) $this->settings->get(SettingKey::EmailVerificationRequired) && ! $user->hasVerifiedEmail()) {
            return ApiError::response(
                $request,
                403,
                'email_unverified',
                'Potwierdź adres e-mail linkiem z wiadomości, aby się zalogować.',
                headers: $baseHeaders,
            );
        }

        $decision = $access->handle($user, Feature::Login);
        if (! $decision->allowed) {
            return ApiError::response(
                $request,
                403,
                'account_suspended',
                $decision->message ?? 'Konto jest zawieszone. Skontaktuj się z administratorem.',
                headers: $baseHeaders,
            );
        }

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $password])->save();
        }

        RateLimiter::clear($emailKey);

        $issued = $issueToken->handle(new IssueMobileTokenData($user, $validated['device_name']));

        return new JsonResponse([
            'data' => [
                'token' => $issued->plainTextToken,
                'token_type' => 'Bearer',
                'device' => $issued->device->toApiArray(),
                'user' => MobileApiContext::userPayload($user, $consents->current($user)),
            ],
        ], 200, MobileApiContext::headers($request, $minAppVersion));
    }

    public function register(Request $request, RegisterAccount $register): JsonResponse
    {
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

        /** @var array{max: int, window_seconds: int} $rate */
        $rate = $this->settings->get(SettingKey::RegistrationRate);
        $ipKey = 'mobile-api:register:ip:'.hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));
        $maxAttempts = max(1, (int) $rate['max']);
        $windowSeconds = max(1, (int) $rate['window_seconds']);

        if (RateLimiter::tooManyAttempts($ipKey, $maxAttempts)) {
            return $this->rateLimited($request, $ipKey, $maxAttempts, $minAppVersion);
        }

        RateLimiter::hit($ipKey, $windowSeconds);

        /** @var array{name: string, email: string, password: string, newsletter?: bool} $validated */
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'confirmed', Password::min((int) $this->settings->get(SettingKey::PasswordMinLength))],
            'terms' => ['accepted'],
            'privacy' => ['accepted'],
            'adult' => ['accepted'],
            'newsletter' => ['sometimes', 'boolean'],
        ]);

        $register->handle(new RegisterAccountData(
            type: AccountType::Aquarist,
            name: $validated['name'],
            email: $validated['email'],
            password: $validated['password'],
            newsletter: (bool) ($validated['newsletter'] ?? false),
            ip: $request->ip(),
        ));

        $verificationRequired = (bool) $this->settings->get(SettingKey::EmailVerificationRequired);

        // Ta sama odpowiedź także dla zajętego adresu (brak enumeracji kont) i bez wydawania tokenu przed aktywacją.
        return new JsonResponse([
            'data' => [
                'status' => $verificationRequired ? 'verification_required' : 'registered',
                'message' => $verificationRequired
                    ? 'Sprawdź skrzynkę i potwierdź adres e-mail, aby się zalogować.'
                    : 'Konto zostało utworzone. Możesz się zalogować.',
            ],
        ], 201, MobileApiContext::headers($request, $minAppVersion));
    }

    public function logout(Request $request, RevokeMobileDevice $revoke): JsonResponse
    {
        $user = MobileApiContext::user($request);
        $token = MobileApiContext::token($request);

        $revoke->handle($user, (int) $token->getKey());

        return new JsonResponse(['data' => ['logged_out' => true]]);
    }

    public function devices(Request $request, ListMobileDevices $list): JsonResponse
    {
        $user = MobileApiContext::user($request);
        $token = MobileApiContext::token($request);

        $devices = array_map(
            static fn (MobileDeviceData $device): array => $device->toApiArray(),
            $list->handle($user, (int) $token->getKey()),
        );

        return new JsonResponse(['data' => $devices]);
    }

    public function revokeDevice(Request $request, int $id, RevokeMobileDevice $revoke): JsonResponse
    {
        $user = MobileApiContext::user($request);

        if (! $revoke->handle($user, $id)) {
            return ApiError::response($request, 404, 'resource_not_found', 'Nie znaleziono wskazanego urządzenia.');
        }

        return new JsonResponse(['data' => ['revoked' => true]]);
    }

    public function revokeOtherDevices(Request $request, RevokeAllMobileDevices $revokeAll): JsonResponse
    {
        $user = MobileApiContext::user($request);
        $token = MobileApiContext::token($request);

        $revokedCount = $revokeAll->handle($user, (int) $token->getKey());

        return new JsonResponse(['data' => ['revoked_count' => $revokedCount]]);
    }

    private function rateLimited(Request $request, string $key, int $limit, string $minAppVersion): JsonResponse
    {
        $retryAfter = max(1, RateLimiter::availableIn($key));

        return ApiError::response(
            $request,
            429,
            'rate_limit_exceeded',
            'Zbyt wiele prób. Spróbuj ponownie później.',
            headers: [
                'Retry-After' => (string) $retryAfter,
                'X-RateLimit-Limit' => (string) $limit,
                'X-RateLimit-Remaining' => '0',
                'X-Min-App-Version' => $minAppVersion,
            ],
        );
    }
}
