<?php

namespace App\Domain\Shops\Models;

/** Źródło nadania wyróżnienia „Promowane”. */
enum FeaturedSource: string
{
    case Admin = 'admin';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrator (pilot)',
            self::Paid => 'Pakiet płatny sklepu',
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
