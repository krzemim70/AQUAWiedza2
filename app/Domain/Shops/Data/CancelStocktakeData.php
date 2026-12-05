<?php

namespace App\Domain\Shops\Data;

/** Wejście akcji anulowania otwartego spisu z natury (bez zmian stanów). */
final readonly class CancelStocktakeData
{
    public function __construct(
        public ?string $reason = null,
    ) {}
}
