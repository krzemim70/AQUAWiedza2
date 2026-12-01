<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\VatRate;

/** Pojedynczy sparsowany wiersz pliku CSV dostawy PZ. */
final readonly class ParsedDeliveryCsvRow
{
    public function __construct(
        public int $line,
        public ?string $ean,
        public ?string $catalogId,
        public ?string $name,
        public string $variant,
        public int $qty,
        public int $unitCostNetGrosze,
        public ?int $unitCostGrossGrosze,
        public ?VatRate $vatRate,
        public ?int $retailPriceGrosze,
        public ?string $expiresAt,
        public bool $toQuarantine,
        public ?string $batchCode,
        public ?string $originDocRef,
    ) {}
}
