<?php

namespace App\Domain\Shops\Data;

/** Wejście akcji zwolnienia żywych zwierząt lub roślin z kwarantanny na salę sprzedaży. */
final readonly class ReleaseFromQuarantineData
{
    public function __construct(
        public int $qty,
        public ?int $batchId = null,
        public ?string $note = null,
        public ?string $idempotencyKey = null,
    ) {}
}
