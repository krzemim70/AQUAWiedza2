<?php

namespace App\Domain\Shops\Data\Payments;

/** Wynik zlecenia zwrotu u operatora płatności. */
final readonly class RefundResult
{
    public function __construct(
        public string $providerRefundId,
        public string $status,
        public ?string $failureReason = null,
    ) {}
}
