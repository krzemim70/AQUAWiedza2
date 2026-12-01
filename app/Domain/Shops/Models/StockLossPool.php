<?php

namespace App\Domain\Shops\Models;

/** Pula magazynowa, z której następuje odpis straty (RW). */
enum StockLossPool: string
{
    case Sellable = 'sellable';
    case Quarantine = 'quarantine';
    case Reserved = 'reserved';

    public function label(): string
    {
        return match ($this) {
            self::Sellable => 'Sala sprzedaży',
            self::Quarantine => 'Kwarantanna',
            self::Reserved => 'Zarezerwowane pod zamówienie',
        };
    }
}
