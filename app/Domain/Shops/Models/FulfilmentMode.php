<?php

namespace App\Domain\Shops\Models;

/** Tryb realizacji zamówienia: wiążące „Na stanie” (Kup i zapłać) albo „Do potwierdzenia” przez sklep. */
enum FulfilmentMode: string
{
    case InStock = 'in_stock';
    case ToConfirm = 'to_confirm';

    public function label(): string
    {
        return match ($this) {
            self::InStock => 'Na stanie',
            self::ToConfirm => 'Do potwierdzenia',
        };
    }
}
