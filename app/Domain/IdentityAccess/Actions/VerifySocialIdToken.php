<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\SocialIdentity;
use App\Domain\IdentityAccess\Exceptions\SocialSignInFailed;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Sprawdza podpis (klucze JWKS dostawcy), wystawcę, odbiorcę, ważność i nonce tokenu ID z natywnego logowania. */
class VerifySocialIdToken
{
    private const JWKS = [
        'google' => 'https://www.googleapis.com/oauth2/v3/certs',
        'apple' => 'https://appleid.apple.com/auth/keys',
    ];

    private const ISSUERS = [
        'google' => ['https://accounts.google.com', 'accounts.google.com'],
        'apple' => ['https://appleid.apple.com'],
    ];

    public function handle(string $provider, string $idToken, ?string $nonce = null, ?string $fullName = null): SocialIdentity
    {
        try {
            $claims = (array) JWT::decode($idToken, JWK::parseKeySet($this->keys($provider), 'RS256'));
        } catch (Throwable) {
            throw new SocialSignInFailed('Token logowania jest nieprawidłowy lub wygasł.');
        }

        $audiences = array_values(array_filter([
            (string) config("services.$provider.client_id"),
            ...(array) config("services.$provider.audiences", []),
        ]));
        $aud = (array) ($claims['aud'] ?? []);
        $sub = (string) ($claims['sub'] ?? '');

        if (! in_array($claims['iss'] ?? null, self::ISSUERS[$provider], true)
            || array_intersect($aud, $audiences) === []
            || $sub === ''
            || ($nonce !== null && ! hash_equals($nonce, (string) ($claims['nonce'] ?? '')))) {
            throw new SocialSignInFailed('Token logowania jest nieprawidłowy lub wygasł.');
        }

        // Apple podaje wartość tekstową "true"; Google logiczną.
        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $name = $provider === 'apple' ? $fullName : ($claims['name'] ?? null);

        return new SocialIdentity($provider, $sub, isset($claims['email']) ? (string) $claims['email'] : null, $verified, is_string($name) ? $name : null);
    }

    /** @return array<string, mixed> */
    private function keys(string $provider): array
    {
        return Cache::remember("social-jwks:$provider", 3600, fn () => Http::timeout(5)->get(self::JWKS[$provider])->throw()->json());
    }
}
