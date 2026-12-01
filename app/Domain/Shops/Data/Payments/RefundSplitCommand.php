<?php

namespace App\Domain\Shops\Data\Payments;

/** Polecenie wykonania zwrotu (pełnego lub częściowego) z subkonta sklepu. */
final readonly class RefundSplitCommand
{
    public function __construct(
        public string $idempotencyKey,
        public string $providerTxId,
        public string $externalMerchantId,
        public int $orderId,
        public int $amountGrosze,
        public int $commissionRefundGrosze,
        public string $currency,
        public string $reasonCode,
        public ?string $note = null,
    ) {}
}
