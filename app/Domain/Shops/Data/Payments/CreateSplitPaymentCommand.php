<?php

namespace App\Domain\Shops\Data\Payments;

use DateTimeInterface;

/** Polecenie utworzenia płatności Marketplace z podziałem na subkonta sklepów (kwoty w groszach). */
final readonly class CreateSplitPaymentCommand
{
    /**
     * @param  list<PaymentAllocationItem>  $allocations
     */
    public function __construct(
        public string $idempotencyKey,
        public ?int $checkoutId,
        public int $totalGrosze,
        public string $currency,
        public string $description,
        public string $buyerEmail,
        public string $returnUrl,
        public string $notifyUrl,
        public DateTimeInterface $expiresAt,
        public array $allocations,
    ) {}
}
