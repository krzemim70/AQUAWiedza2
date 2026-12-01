<?php

namespace App\Domain\Shops\Data\Payments;

/** Wynik utworzenia transakcji u operatora płatności. */
final readonly class CreatedPaymentResult
{
    public function __construct(
        public string $providerTxId,
        public string $status,
        public ?string $redirectUrl = null,
    ) {}
}
