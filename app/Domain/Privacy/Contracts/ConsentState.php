<?php

namespace App\Domain\Privacy\Contracts;

use App\Domain\Privacy\Data\ConsentChoice;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Http\Request;

/** Kontrakt odczytu stanu zgody na ciasteczka dla modułów aplikacji i warstwy HTTP. */
class ConsentState
{
    public const COOKIE_NAME = 'aikwarium_consent';

    public const RECENT_COOKIE = 'aikwarium_recent';

    public const CITY_COOKIE = 'aikwarium_city';

    public const STATISTICS_COOKIE = 'aikwarium_stats_id';

    /** @var list<string> */
    public const PERSONALIZATION_COOKIES = [
        self::RECENT_COOKIE,
        self::CITY_COOKIE,
    ];

    /** @var list<string> */
    public const STATISTICS_COOKIES = [
        self::STATISTICS_COOKIE,
    ];

    public function __construct(
        private Settings $settings,
    ) {}

    public function allowsPersonalization(?Request $request = null): bool
    {
        $choice = $this->current($request);

        return $choice !== null && $choice->personalization;
    }

    public function allowsMarketing(?Request $request = null): bool
    {
        $choice = $this->current($request);

        return $choice !== null && $choice->marketing;
    }

    public function allowsStatistics(?Request $request = null): bool
    {
        $choice = $this->current($request);

        return $choice !== null && $choice->statistics;
    }

    public function needsBanner(?Request $request = null): bool
    {
        return $this->current($request) === null;
    }

    public function current(?Request $request = null): ?ConsentChoice
    {
        if ($request === null && app()->bound('request')) {
            $request = app('request');
        }

        if ($request === null) {
            return null;
        }

        $raw = $request->cookie(self::COOKIE_NAME);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return $this->fromRawCookie($raw);
    }

    public function fromRawCookie(?string $raw): ?ConsentChoice
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return ConsentChoice::fromCookieValue($raw, $this->currentVersion());
    }

    public function currentVersion(): string
    {
        $config = $this->settings->get(SettingKey::CookieConsent);

        return is_array($config) && is_string($config['version'] ?? null) && $config['version'] !== ''
            ? $config['version'].'.2'
            : '1.2';
    }

    public function ttlDays(): int
    {
        $config = $this->settings->get(SettingKey::CookieConsent);

        return is_array($config) && is_int($config['ttl_days'] ?? null) && $config['ttl_days'] >= 1
            ? $config['ttl_days']
            : 180;
    }
}
