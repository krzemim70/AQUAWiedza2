<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;

/**
 * Wejście akcji zapisu pozycji kartoteki magazynowej sklepu.
 * Dla pozycji prywatnej spoza katalogu `area` i `legacyId` są `null`.
 * Przy edycji istniejącej pozycji początkowe `sellableQty` i `quarantineQty` są ignorowane — stany zmienia wyłącznie `AdjustStockItem` lub akcje ruchów.
 */
final readonly class StockItemData
{
    public function __construct(
        public int $locationId,
        public string $name,
        public ?Area $area = null,
        public ?string $legacyId = null,
        public string $variant = '',
        public ?string $sku = null,
        public ?string $ean = null,
        public StockUnit $unit = StockUnit::Pcs,
        public VatRate $vatRate = VatRate::Rate23,
        public int $retailPriceGrosze = 0,
        public ?int $lastCostNetGrosze = null,
        public ?int $lastCostGrossGrosze = null,
        public int $sellableQty = 0,
        public int $quarantineQty = 0,
        public int $minQty = 0,
        public bool $tracksBatches = false,
        public bool $active = true,
        public ?int $linkOfferId = null,
        public ?string $idempotencyKey = null,
    ) {}
}
