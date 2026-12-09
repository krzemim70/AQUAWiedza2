<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\MobileDeviceData;
use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/** Zwraca listę aktywnych urządzeń mobilnych konta oraz dane urządzeń do eksportu RODO. */
class ListMobileDevices
{
    public function __construct(private Settings $settings) {}

    /** @return list<MobileDeviceData> */
    public function handle(User $user, ?int $currentTokenId = null): array
    {
        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::MobileApi);
        $now = now();

        $tokens = $user->tokens()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();

        $devices = [];
        foreach ($tokens as $token) {
            if (! MobileTokenPolicy::isMobileToken($token) || MobileTokenPolicy::isExpired($token, $config, $now)) {
                continue;
            }

            $devices[] = MobileDeviceData::fromToken($token, $currentTokenId);
        }

        return $devices;
    }

    /** @return list<array<string, mixed>> */
    public function exportFor(User $user): array
    {
        $tokens = $user->tokens()
            ->orderBy('id')
            ->get();

        $exported = [];
        foreach ($tokens as $token) {
            if (! MobileTokenPolicy::isMobileToken($token)) {
                continue;
            }

            $exported[] = [
                'id' => (int) $token->getKey(),
                'name' => (string) $token->name,
                'created_at' => $token->created_at instanceof DateTimeInterface
                    ? Carbon::instance($token->created_at)->utc()->toISOString()
                    : null,
                'last_used_at' => $token->last_used_at instanceof DateTimeInterface
                    ? Carbon::instance($token->last_used_at)->utc()->toISOString()
                    : null,
                'expires_at' => $token->expires_at instanceof DateTimeInterface
                    ? Carbon::instance($token->expires_at)->utc()->toISOString()
                    : null,
            ];
        }

        return $exported;
    }
}
