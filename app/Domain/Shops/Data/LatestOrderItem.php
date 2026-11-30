<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\OrderState;
use Carbon\CarbonInterface;

/** Skrócone dane ostatniego zamówienia dla pulpitu operatora (bez kontaktu klienta). */
final readonly class LatestOrderItem
{
    public function __construct(
        public int $id,
        public ?string $ean13,
        public string $shopName,
        public OrderState $state,
        public int $totalGrosze,
        public CarbonInterface $createdAt,
    ) {}
}
