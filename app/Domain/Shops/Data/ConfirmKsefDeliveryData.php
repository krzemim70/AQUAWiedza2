<?php

namespace App\Domain\Shops\Data;

use DateTimeInterface;

/** Wejście akcji zatwierdzenia szkicu dostawy PZ z faktury XML KSeF (FA(3)). */
final readonly class ConfirmKsefDeliveryData
{
    /**
     * @param  list<ConfirmKsefDeliveryLineData>  $lines
     */
    public function __construct(
        public int $locationId,
        public string $docNumber,
        public DateTimeInterface $issuedOn,
        public string $sellerNip,
        public string $sellerName,
        public array $lines,
        public ?string $sellerEmail = null,
        public ?string $sellerPhone = null,
        public ?DateTimeInterface $dueOn = null,
        public ?string $ksefRef = null,
        public ?string $note = null,
        public bool $updateOfferPrices = true,
        public ?string $idempotencyKey = null,
    ) {}
}
