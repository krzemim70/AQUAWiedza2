<?php

namespace App\Domain\Shops\Models;

/** Źródło aktualizacji stanu ilościowego oferty sklepu. */
enum StockSource: string
{
    case Manual = 'manual';
    case Backoffice = 'backoffice';
    case Integration = 'integration';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Ręczny / CSV',
            self::Backoffice => 'Magazyn sklepu',
            self::Integration => 'Integracja API',
        };
    }
}
