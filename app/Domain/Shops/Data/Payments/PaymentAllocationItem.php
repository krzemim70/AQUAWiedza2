<?php

namespace App\Domain\Shops\Data\Payments;

/** Pojedyncza pozycja podziału (split) wpłaty online na subkonto sklepu. */
final readonly class PaymentAllocationItem
{
    public function __construct(
        public int $orderId,
        public int $shopId,
        public string $externalMerchantId,
        public int $grossGrosze,
        public int $commissionGrosze,
        public int $netShopGrosze,
        public string $description,
    ) {}
}
