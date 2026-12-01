<?php

namespace App\Domain\Shops\Data\Payments;

/** Dane sklepu przekazywane do rejestracji lub synchronizacji konta submerchanta (KYC). */
final readonly class MerchantOnboardingData
{
    public function __construct(
        public int $shopId,
        public string $name,
        public string $nip,
        public ?string $address = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $ibanMasked = null,
    ) {}
}
