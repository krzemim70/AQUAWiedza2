<?php

namespace App\Domain\Aquarium\Data;

use Carbon\CarbonInterface;

final readonly class SupplyData
{
    public function __construct(
        public string $catalogId,
        public string $unit,
        public string $packageAmount,
        public ?string $doseAmount = null,
        public ?string $remainingAmount = null,
        public ?string $dosePerLiters = null,
        public ?int $intervalDays = null,
        public ?int $preferredShopId = null,
        public ?CarbonInterface $openedAt = null,
        public ?string $manualReminderOn = null,
        public bool $useVerifiedDosage = false,
    ) {}
}
