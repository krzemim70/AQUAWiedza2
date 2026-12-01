<?php

namespace App\Domain\Campaigns\Data;

use App\Domain\Campaigns\Models\CampaignState;
use DateTimeInterface;

/** Publiczne i między-modułowe podsumowanie kampanii promocyjnej (tylko odczyt). */
final readonly class CampaignSummary
{
    public function __construct(
        public int $id,
        public string $slug,
        public string $name,
        public ?string $description,
        public string $badgeText,
        public DateTimeInterface $startsAt,
        public DateTimeInterface $endsAt,
        public ?int $minDiscountPercent,
        public CampaignState $state,
    ) {}

    public function isActive(?DateTimeInterface $at = null): bool
    {
        $at ??= now();

        return $this->state === CampaignState::Published
            && $this->startsAt <= $at
            && $at < $this->endsAt;
    }
}
