<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;

/** Migawka odebranej pozycji zamówienia przekazywana innym modułom w zdarzeniu `OrderPickedUp`. */
final readonly class PickedUpOrderItem
{
    public function __construct(
        public int $orderItemId,
        public int $offerId,
        public Area $area,
        public string $legacyId,
        public string $name,
        public string $variant,
        public ?string $ean,
        public int $qty,
        public int $priceGrosze,
    ) {}
}
