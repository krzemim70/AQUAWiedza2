<?php

namespace App\Domain\Analytics\Models;

/** Kanał pochodzenia zdarzenia telemetrycznego. */
enum AnalyticsChannel: string
{
    case Web = 'web';
    case App = 'app';

    public function label(): string
    {
        return match ($this) {
            self::Web => 'Strona (web)',
            self::App => 'Aplikacja (app)',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $channel): string => $channel->value, self::cases());
    }
}
