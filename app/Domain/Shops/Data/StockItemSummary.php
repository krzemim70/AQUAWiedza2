<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;

/**
 * Typowane podsumowanie pozycji kartoteki magazynowej dla innych modułów (bez ujawniania modelu Eloquent).
 */
final readonly class StockItemSummary
{
    public function __construct(
        public int $id,
        public int $shopId,
        public int $locationId,
        public ?Area $area,
        public ?string $legacyId,
        public string $variant,
        public string $name,
        public ?string $sku,
        public ?string $ean,
        public ?string $internalEan13,
        public StockUnit $unit,
        public VatRate $vatRate,
        public int $retailPriceGrosze,
        public ?int $lastCostNetGrosze,
        public ?int $lastCostGrossGrosze,
        public int $sellableQty,
        public int $quarantineQty,
        public int $reservedQty,
        public int $minQty,
        public bool $tracksBatches,
        public int $version,
        public bool $active,
        public ?int $offerId,
    ) {}

    public function isPrivate(): bool
    {
        return $this->area === null || $this->legacyId === null;
    }
}
