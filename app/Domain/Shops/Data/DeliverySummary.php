<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\DeliverySource;
use Carbon\CarbonImmutable;

/** Typowane podsumowanie dostawy PZ dla innych modułów. */
final readonly class DeliverySummary
{
    public function __construct(
        public int $id,
        public int $shopId,
        public int $locationId,
        public ?int $supplierId,
        public ?string $supplierName,
        public string $docNumber,
        public string $issuedOn,
        public CarbonImmutable $receivedAt,
        public ?string $dueOn,
        public ?CarbonImmutable $paidAt,
        public int $totalNetGrosze,
        public int $totalGrossGrosze,
        public DeliverySource $source,
        public int $itemsCount,
    ) {}
}
