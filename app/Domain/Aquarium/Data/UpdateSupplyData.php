<?php

namespace App\Domain\Aquarium\Data;

use Carbon\CarbonInterface;

final readonly class UpdateSupplyData
{
    public function __construct(
        public bool $hasPackageAmount = false,
        public ?string $packageAmount = null,
        public bool $hasRemainingAmount = false,
        public ?string $remainingAmount = null,
        public bool $hasOpenedAt = false,
        public ?CarbonInterface $openedAt = null,
        public bool $hasIntervalDays = false,
        public ?int $intervalDays = null,
        public bool $hasManualReminderOn = false,
        public ?string $manualReminderOn = null,
        public bool $hasPreferredShopId = false,
        public ?int $preferredShopId = null,
    ) {}
}
