<?php

namespace App\Domain\Shops\Models;

/** Stan wyróżnienia „Promowane”. */
enum FeaturedOfferState: string
{
    case Active = 'active';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktywne',
            self::Ended => 'Zakończone',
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
