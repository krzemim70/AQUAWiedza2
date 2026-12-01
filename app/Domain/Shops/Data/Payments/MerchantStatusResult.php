<?php

namespace App\Domain\Shops\Data\Payments;

/** Zsynchronizowany stan weryfikacji konta submerchanta u operatora płatności. */
final readonly class MerchantStatusResult
{
    public function __construct(
        public string $externalMerchantId,
        public ?string $externalPosId,
        public string $kycStatus,
        public ?string $payoutIbanMasked = null,
    ) {}
}
