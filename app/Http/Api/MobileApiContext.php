<?php

namespace App\Http\Api;

use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use RuntimeException;

/** Odczyt uwierzytelnionego użytkownika i tokenu Sanctum z bieżącego żądania API mobilnego. */
final class MobileApiContext
{
    public const ATTR_USER = 'mobile_api.user';

    public const ATTR_TOKEN = 'mobile_api.token';

    public static function user(Request $request): User
    {
        $user = $request->attributes->get(self::ATTR_USER);
        if (! $user instanceof User) {
            throw new RuntimeException('Brak uwierzytelnionego użytkownika w kontekście żądania API.');
        }

        return $user;
    }

    public static function optionalUser(Request $request): ?User
    {
        $user = $request->attributes->get(self::ATTR_USER);

        return $user instanceof User ? $user : null;
    }

    public static function token(Request $request): PersonalAccessToken
    {
        $token = $request->attributes->get(self::ATTR_TOKEN);
        if (! $token instanceof PersonalAccessToken) {
            throw new RuntimeException('Brak uwierzytelnionego tokenu w kontekście żądania API.');
        }

        return $token;
    }

    public static function optionalToken(Request $request): ?PersonalAccessToken
    {
        $token = $request->attributes->get(self::ATTR_TOKEN);

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /** @return array<string, mixed> */
    public static function config(Settings $settings): array
    {
        /** @var array<string, mixed> $config */
        $config = $settings->get(SettingKey::MobileApi);

        return $config;
    }

    public static function minAppVersion(Settings $settings): string
    {
        return (string) (self::config($settings)['min_app_version'] ?? '1.0.0');
    }

    /**
     * @param  array<string, string|int>  $extra
     * @return array<string, string|int>
     */
    public static function headers(Request $request, string $minAppVersion, array $extra = []): array
    {
        return [
            'X-Request-Id' => ApiError::requestId($request),
            'X-Min-App-Version' => $minAppVersion,
            ...$extra,
        ];
    }

    /** @return array<string, mixed> */
    public static function userPayload(User $user, bool $consentsCurrent): array
    {
        $tier = $user->tier();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'city' => $user->city,
            'tier' => $tier->value,
            'plan' => MobileTokenPolicy::planLabel($tier),
            'fishroom_ends_at' => $user->fishroom_ends_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'email_verified_at' => $user->email_verified_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'consents_current' => $consentsCurrent,
        ];
    }
}
