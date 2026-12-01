<?php

namespace App\Domain\Shops\Models;

/** Jednostka miary pozycji kartoteki magazynowej sklepu. */
enum StockUnit: string
{
    case Pcs = 'pcs';
    case Pack = 'pack';
    case Kg = 'kg';
    case Liter = 'l';

    public function label(): string
    {
        return match ($this) {
            self::Pcs => 'szt.',
            self::Pack => 'op.',
            self::Kg => 'kg',
            self::Liter => 'l',
        };
    }
}
