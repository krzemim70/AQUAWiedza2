<?php

namespace App\Domain\Shops\Models;

/** Sposób realizacji zamówienia: odbiór osobisty w placówce, dowóz lokalny albo wysyłka kurierska. */
enum FulfilmentMethod: string
{
    case Pickup = 'pickup';
    case Delivery = 'delivery';
    case Shipping = 'shipping';

    public function label(): string
    {
        return match ($this) {
            self::Pickup => 'Odbiór osobisty',
            self::Delivery => 'Dowóz lokalny',
            self::Shipping => 'Wysyłka kurierska',
        };
    }
}
