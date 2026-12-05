<?php

namespace App\Domain\Shops\Models;

/** Tryb rejestracji ilości podczas spisu z natury: nadpisanie wartości albo dodanie (skan). */
enum StocktakeCountMode: string
{
    case Set = 'set';
    case Increment = 'increment';
}
