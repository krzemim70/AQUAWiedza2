<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\VatRate;
use DateTimeInterface;

/** Dane wejściowe do ręcznego zapisu wpisu przychodu lub kosztu sklepu. */
final readonly class RecordCashflowEntryData
{
    public function __construct(
        public CashflowDirection $direction,
        public CashflowCategory $category,
        public int $amountGrossGrosze,
        public string $description,
        public ?int $amountNetGrosze = null,
        public ?VatRate $vatRate = null,
        public ?int $locationId = null,
        public ?DateTimeInterface $occurredOn = null,
        public ?DateTimeInterface $dueOn = null,
        public ?DateTimeInterface $paidAt = null,
        public ?string $idempotencyKey = null,
    ) {}
}
