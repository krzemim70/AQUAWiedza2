<?php

namespace App\Domain\Campaigns\Data;

use DateTimeInterface;

/** Wejście formularza tworzenia lub edycji banera reklamowego. */
final readonly class AdBannerData
{
    public function __construct(
        public int $slotId,
        public string $title,
        public string $imagePath,
        public ?int $imageWidth,
        public ?int $imageHeight,
        public string $altText,
        public string $targetUrl,
        public DateTimeInterface $startsAt,
        public DateTimeInterface $endsAt,
        public int $priority = 0,
        public ?string $areaFilter = null,
        public ?string $city = null,
        public bool $active = true,
    ) {}
}
