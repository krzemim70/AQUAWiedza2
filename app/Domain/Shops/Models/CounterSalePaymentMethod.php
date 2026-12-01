<?php

namespace App\Domain\Shops\Models;

/** Metoda płatności przy sprzedaży stacjonarnej z lady. */
enum CounterSalePaymentMethod: string
{
    case Cash = 'cash';
    case Card = 'card';
    case Blik = 'blik';
    case Transfer = 'transfer';

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Gotówka',
            self::Card => 'Karta płatnicza',
            self::Blik => 'BLIK',
            self::Transfer => 'Przelew',
        };
    }
}
