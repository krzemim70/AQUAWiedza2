<?php

namespace App\Domain\Shops\Services\Models;

enum ServicePriceUnit: string
{
    case Service = 'service';
    case Hour = 'hour';
    case Liter = 'liter';

    public function label(): string
    {
        return match ($this) {
            self::Service => 'za usługę',
            self::Hour => 'za godzinę',
            self::Liter => 'za litr',
        };
    }

    public function unitSuffix(): string
    {
        return match ($this) {
            self::Service => 'usługę',
            self::Hour => 'godz.',
            self::Liter => 'l',
        };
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
