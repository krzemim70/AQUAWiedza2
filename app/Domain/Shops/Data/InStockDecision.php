<?php

namespace App\Domain\Shops\Data;

use DateTimeInterface;

/** Wynik oceny kwalifikacji oferty do statusu „Na stanie”. */
final readonly class InStockDecision
{
    public function __construct(
        public bool $eligible,
        public string $reason,
        public ?DateTimeInterface $freshUntil = null,
    ) {}
}
