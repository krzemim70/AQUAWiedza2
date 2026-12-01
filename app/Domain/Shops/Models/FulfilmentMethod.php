<?php

namespace App\Domain\Shops\Models;

/** Sposób realizacji zamówienia: odbiór osobisty w placówce albo dowóz lokalny z placówki. */
enum FulfilmentMethod: string
{
    case Pickup = 'pickup';
    case Delivery = 'delivery';

    public function label(): string
    {
        return match ($this) {
            self::Pickup => 'Odbiór osobisty',
            self::Delivery => 'Dowóz lokalny',
        };
    }
}
