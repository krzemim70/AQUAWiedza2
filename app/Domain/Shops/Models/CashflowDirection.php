<?php

namespace App\Domain\Shops\Models;

/** Kierunek wpisu w operacyjnym rejestrze przepływów pieniężnych sklepu. */
enum CashflowDirection: string
{
    case Income = 'income';
    case Expense = 'expense';

    public function label(): string
    {
        return match ($this) {
            self::Income => 'Przychód',
            self::Expense => 'Rozchód / koszt',
        };
    }
}
