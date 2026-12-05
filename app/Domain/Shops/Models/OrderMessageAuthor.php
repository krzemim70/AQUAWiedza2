<?php

namespace App\Domain\Shops\Models;

enum OrderMessageAuthor: string
{
    case Customer = 'customer';
    case Shop = 'shop';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Klient',
            self::Shop => 'Sklep',
            self::System => 'System',
        };
    }
}
