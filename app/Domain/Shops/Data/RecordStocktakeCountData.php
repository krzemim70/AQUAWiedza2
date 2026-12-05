<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\StocktakeCountMode;

/** Wejście akcji rejestracji policzonej ilości (ręczne ustawienie lub dodanie skanem). */
final readonly class RecordStocktakeCountData
{
    public function __construct(
        public int $stockItemId,
        public int $qty = 1,
        public StocktakeCountMode $mode = StocktakeCountMode::Set,
        public ?string $note = null,
        public bool $updateNote = false,
    ) {}
}
