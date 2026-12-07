<?php

namespace App\Domain\Shops\Services\Models;

enum ServiceRequestMessageAuthor: string
{
    case Customer = 'customer';
    case Shop = 'shop';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Klient',
            self::Shop => 'Usługodawca',
            self::System => 'System',
        };
    }
}
