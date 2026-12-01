<?php

namespace App\Domain\Shops\Models;

enum PaymentMode: string
{
    case AtPickup = 'at_pickup';
    case Online = 'online';

    public function label(): string
    {
        return match ($this) {
            self::AtPickup => 'W sklepie przy odbiorze',
            self::Online => 'Płatność online',
        };
    }
}
