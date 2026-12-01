<?php

namespace App\Domain\Shops\Data;

use DateTimeInterface;

/** Wejście akcji przyjęcia dostawy PZ z pliku CSV hurtowni. */
final readonly class DeliveryCsvImportData
{
    public function __construct(
        public int $locationId,
        public string $docNumber,
        public DateTimeInterface $issuedOn,
        public string $csvBytes,
        public ?int $supplierId = null,
        public ?DateTimeInterface $dueOn = null,
        public ?DateTimeInterface $receivedAt = null,
        public ?string $note = null,
        public bool $autoCreateStockItems = true,
        public bool $updateOfferPrices = true,
        public ?string $idempotencyKey = null,
    ) {}
}
