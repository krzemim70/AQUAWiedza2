<?php

namespace App\Domain\Shops\Models;

/** Zakres wyświetlania wyróżnionej oferty („Promowane”). */
enum FeaturedPlacement: string
{
    case Home = 'home';
    case Category = 'category';
    case Product = 'product';
    case All = 'all';

    public function label(): string
    {
        return match ($this) {
            self::Home => 'Strona główna',
            self::Category => 'Katalog sklepu (działy)',
            self::Product => 'Strona produktu',
            self::All => 'Wszystkie miejsca',
        };
    }

    public function matches(self $target): bool
    {
        return $this === self::All || $target === self::All || $this === $target;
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
