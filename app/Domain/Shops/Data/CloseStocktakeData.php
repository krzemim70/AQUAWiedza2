<?php

namespace App\Domain\Shops\Data;

/** Wejście akcji zamknięcia spisu z natury i zaksięgowania różnic ruchami INW. */
final readonly class CloseStocktakeData
{
    public function __construct(
        public bool $treatUncountedAsZero = false,
        public ?string $note = null,
        public ?string $idempotencyKey = null,
    ) {}
}
