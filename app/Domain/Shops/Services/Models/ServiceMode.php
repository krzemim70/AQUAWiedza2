<?php

namespace App\Domain\Shops\Services\Models;

enum ServiceMode: string
{
    case Stationary = 'stationary';
    case Onsite = 'onsite';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Stationary => 'Stacjonarnie',
            self::Onsite => 'Z dojazdem',
            self::Both => 'Stacjonarnie i z dojazdem',
        };
    }

    public function includesStationary(): bool
    {
        return $this === self::Stationary || $this === self::Both;
    }

    public function includesOnsite(): bool
    {
        return $this === self::Onsite || $this === self::Both;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
