<?php

namespace App\Domain\Campaigns\Data;

use DateTimeInterface;

/** Wejście formularza tworzenia lub edycji kampanii promocyjnej. */
final readonly class CampaignData
{
    public function __construct(
        public string $slug,
        public string $name,
        public ?string $description,
        public string $badgeText,
        public DateTimeInterface $startsAt,
        public DateTimeInterface $endsAt,
        public ?int $minDiscountPercent = null,
    ) {}
}
