<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Actions\ListMobileDevices;
use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Actions\RevokeAllMobileDevices;
use App\Domain\IdentityAccess\Actions\RevokeMobileDevice;
use App\Domain\IdentityAccess\Actions\SignInWithSocialIdentity;
use App\Domain\IdentityAccess\Actions\VerifySocialIdToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Data\MobileDeviceData;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Exceptions\SocialSignInFailed;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\SocialProviders;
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
    /** Stały skrót bcrypt (koszt 12) dla nieistniejącego adresu e-mail, aby czas odpowiedzi nie zdradzał istnienia konta. */
    private const DUMMY_PASSWORD_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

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
            'password' => ['required', 'string', 'max:1024'],
            'device_name' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        $normalizedEmail = mb_strtolower(trim($validated['email']));
        $ip = (string) ($request->ip() ?? 'unknown');
        $appKey = (string) config('app.key');
        $ipKey = 'mobile-api:login:ip:'.hash_hmac('sha256', $ip, $appKey);
        $emailIpKey = 'mobile-api:login:email-ip:'.hash_hmac('sha256', $normalizedEmail.'|'.$ip, $appKey);
        $emailGlobalKey = 'mobile-api:login:email:'.hash_hmac('sha256', $normalizedEmail, $appKey);

        $ipLimit = max(1, (int) ($config['login_per_ip_per_minute'] ?? 20));
        $emailIpLimit = max(1, (int) ($config['login_per_email_per_minute'] ?? 5));
        $emailGlobalLimit = max(1, (int) ($config['login_per_email_global_max'] ?? 30));
        $emailGlobalWindow = max(1, (int) ($config['login_per_email_global_window_seconds'] ?? 900));

        if (RateLimiter::tooManyAttempts($ipKey, $ipLimit)) {
            return $this->rateLimited($request, $ipKey, $ipLimit, $minAppVersion);
        }

        if (RateLimiter::tooManyAttempts($emailIpKey, $emailIpLimit)) {
            return $this->rateLimited($request, $emailIpKey, $emailIpLimit, $minAppVersion);
        }

        if (RateLimiter::tooManyAttempts($emailGlobalKey, $emailGlobalLimit)) {
            return $this->rateLimited($request, $emailGlobalKey, $emailGlobalLimit, $minAppVersion);
        }

        RateLimiter::hit($ipKey, 60);
        RateLimiter::hit($emailIpKey, 60);
        RateLimiter::hit($emailGlobalKey, $emailGlobalWindow);

        $user = User::where('email', $normalizedEmail)->first();
        $password = $validated['password'];
        $passwordValid = Hash::check($password, $user instanceof User ? $user->password : self::DUMMY_PASSWORD_HASH);

        if (! $user instanceof User || ! $passwordValid) {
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

        RateLimiter::clear($emailIpKey);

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

    /** Logowanie tokenem ID z natywnego okna Google lub Apple; ta sama odpowiedź i limity IP co `login`. */
    public function social(
        Request $request,
        SocialProviders $providers,
        VerifySocialIdToken $verify,
        SignInWithSocialIdentity $signIn,
        ResolveAccess $access,
        AcceptConsents $consents,
        IssueMobileToken $issueToken,
    ): JsonResponse {
        $config = MobileApiContext::config($this->settings);
        $minAppVersion = (string) ($config['min_app_version'] ?? '1.0.0');
        $baseHeaders = ['X-Min-App-Version' => $minAppVersion];

        if (! (bool) ($config['enabled'] ?? true)) {
            return ApiError::response($request, 503, 'api_disabled', 'API aplikacji mobilnej jest chwilowo wyłączone.', headers: $baseHeaders);
        }

        $provider = (string) $request->input('provider');
        if (! $providers->enabled($provider)) {
            return ApiError::response($request, 404, 'resource_not_found', 'Ten sposób logowania jest niedostępny.', headers: $baseHeaders);
        }

        $ipKey = 'mobile-api:login:ip:'.hash_hmac('sha256', (string) ($request->ip() ?? 'unknown'), (string) config('app.key'));
        $ipLimit = max(1, (int) ($config['login_per_ip_per_minute'] ?? 20));
        if (RateLimiter::tooManyAttempts($ipKey, $ipLimit)) {
            return $this->rateLimited($request, $ipKey, $ipLimit, $minAppVersion);
        }
        RateLimiter::hit($ipKey, 60);

        /** @var array{id_token: string, device_name: string, nonce?: string|null, full_name?: string|null} $validated */
        $validated = $request->validate([
            'id_token' => ['required', 'string', 'max:8192'],
            'device_name' => ['required', 'string', 'min:2', 'max:100'],
            'nonce' => ['nullable', 'string', 'max:255'],
            'full_name' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $identity = $verify->handle($provider, $validated['id_token'], $validated['nonce'] ?? null, $validated['full_name'] ?? null);
        } catch (SocialSignInFailed $e) {
            return ApiError::response($request, 401, 'invalid_credentials', $e->getMessage(), headers: $baseHeaders);
        }

        try {
            $user = $signIn->handle($identity);
        } catch (SocialSignInFailed $e) {
            return ApiError::response($request, 422, 'validation_failed', $e->getMessage(), headers: $baseHeaders);
        }

        $decision = $access->handle($user, Feature::Login);
        if (! $decision->allowed) {
            return ApiError::response($request, 403, 'account_suspended', $decision->message ?? 'Konto jest zawieszone. Skontaktuj się z administratorem.', headers: $baseHeaders);
        }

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
            'password' => ['required', 'string', 'max:1024', 'confirmed', Password::min((int) $this->settings->get(SettingKey::PasswordMinLength))],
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
