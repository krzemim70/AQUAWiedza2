<?php

namespace App\Domain\Shops\Models;

/** Stan spisu z natury w magazynie sklepu. */
enum StocktakeState: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Otwarty',
            self::Closed => 'Zamknięty',
            self::Cancelled => 'Anulowany',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Closed => 'success',
            self::Cancelled => 'gray',
        };
    }
}
