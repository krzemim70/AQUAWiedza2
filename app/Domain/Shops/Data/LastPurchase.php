<?php

namespace App\Domain\Shops\Data;

use Carbon\CarbonImmutable;

/** Informacja o ostatnim odebranym zakupie danego produktu przez użytkownika. */
final readonly class LastPurchase
{
    public function __construct(
        public int $orderId,
        public int $orderItemId,
        public int $offerId,
        public int $shopId,
        public string $shopName,
        public string $catalogId,
        public string $variant,
        public int $priceGrosze,
        public CarbonImmutable $purchasedAt,
    ) {}
}
