<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\VatRate;
use Carbon\CarbonImmutable;

/** Skrót pojedynczego wpisu przepływów pieniężnych sklepu dla kontraktów odczytu i raportów. */
final readonly class CashflowEntrySummary
{
    /**
     * @param  array<array-key, array{rate: string, label: string, gross_grosze: int, net_grosze: int, vat_grosze: int}>|null  $vatSummary
     */
    public function __construct(
        public int $id,
        public int $shopId,
        public ?int $locationId,
        public CashflowDirection $direction,
        public CashflowCategory $category,
        public int $amountGrossGrosze,
        public ?int $amountNetGrosze,
        public ?VatRate $vatRate,
        public ?array $vatSummary,
        public string $occurredOn,
        public ?string $dueOn,
        public ?CarbonImmutable $paidAt,
        public ?string $sourceType,
        public ?int $sourceId,
        public string $description,
    ) {}
}
