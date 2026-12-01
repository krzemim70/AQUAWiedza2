<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\DeliverySource;
use DateTimeInterface;

/** Wejście akcji przyjęcia dostawy PZ do magazynu placówki sklepu. */
final readonly class DeliveryData
{
    /**
     * @param  list<DeliveryLineData>  $lines
     */
    public function __construct(
        public int $locationId,
        public string $docNumber,
        public DateTimeInterface $issuedOn,
        public array $lines,
        public ?int $supplierId = null,
        public ?DateTimeInterface $dueOn = null,
        public ?DateTimeInterface $receivedAt = null,
        public ?string $ksefRef = null,
        public ?string $note = null,
        public DeliverySource $source = DeliverySource::Manual,
        public ?string $idempotencyKey = null,
    ) {}
}
