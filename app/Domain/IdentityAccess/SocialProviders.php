<?php

namespace App\Domain\IdentityAccess;

use App\Domain\IdentityAccess\Models\SocialAccount;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;

/** Dostawca działa, gdy jest włączony w ustawieniach i ma komplet kluczy w konfiguracji serwera. */
class SocialProviders
{
    private const REQUIRED = [
        'google' => ['client_id', 'client_secret'],
        'apple' => ['client_id', 'team_id', 'key_id', 'private_key'],
    ];

    public function __construct(private Settings $settings) {}

    public function enabled(string $provider): bool
    {
        if (! isset(self::REQUIRED[$provider])) {
            return false;
        }

        $key = $provider === 'google' ? SettingKey::SocialLoginGoogle : SettingKey::SocialLoginApple;
        if (! (bool) $this->settings->get($key)) {
            return false;
        }

        foreach (self::REQUIRED[$provider] as $field) {
            if (trim((string) config("services.$provider.$field")) === '') {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, bool> */
    public function flags(): array
    {
        return array_combine(SocialAccount::PROVIDERS, array_map($this->enabled(...), SocialAccount::PROVIDERS));
    }
}
