<?php

namespace App\Domain\IdentityAccess;

use App\Domain\IdentityAccess\Models\Tier;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/** Zasady tokenów urządzeń aplikacji mobilnej: zdolność, wygasanie i etykieta planu. */
final class MobileTokenPolicy
{
    public const ABILITY = 'mobile:app';

    public static function isMobileToken(PersonalAccessToken $token): bool
    {
        return is_array($token->abilities) && in_array(self::ABILITY, $token->abilities, true);
    }

    /** @param array<string, mixed> $config */
    public static function isExpired(PersonalAccessToken $token, array $config, ?CarbonInterface $now = null): bool
    {
        $reference = $now !== null ? Carbon::instance($now) : now();

        if ($token->expires_at instanceof DateTimeInterface && Carbon::instance($token->expires_at)->lte($reference)) {
            return true;
        }

        $maxAgeDays = max(1, (int) ($config['max_age_days'] ?? 365));
        $createdAt = $token->created_at instanceof DateTimeInterface
            ? Carbon::instance($token->created_at)
            : null;
        if ($createdAt !== null && $createdAt->lte($reference->copy()->subDays($maxAgeDays))) {
            return true;
        }

        $idleDays = max(1, (int) ($config['idle_days'] ?? 60));
        $lastUsedAt = $token->last_used_at instanceof DateTimeInterface
            ? Carbon::instance($token->last_used_at)
            : null;
        $lastActivityAt = $lastUsedAt ?? $createdAt;
        if ($lastActivityAt !== null && $lastActivityAt->lte($reference->copy()->subDays($idleDays))) {
            return true;
        }

        return false;
    }

    public static function planLabel(Tier $tier): string
    {
        return match ($tier) {
            Tier::Fishroom => 'Pro',
            Tier::Tank => 'Free',
            Tier::Drop => 'Gość',
        };
    }
}
