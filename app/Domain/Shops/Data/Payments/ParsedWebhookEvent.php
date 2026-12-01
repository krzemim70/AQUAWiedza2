<?php

namespace App\Domain\Shops\Data\Payments;

use DateTimeInterface;

/** Zweryfikowane i sparsowane zdarzenie webhooka operatora płatności. */
final readonly class ParsedWebhookEvent
{
    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function __construct(
        public string $eventId,
        public string $providerTxId,
        public string $eventType,
        public string $status,
        public int $amountGrosze,
        public string $currency,
        public DateTimeInterface $occurredAt,
        public array $rawPayload,
        public ?string $providerRefundId = null,
        public ?string $failureReason = null,
    ) {}
}
