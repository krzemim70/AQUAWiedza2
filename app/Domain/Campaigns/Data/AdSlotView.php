<?php

namespace App\Domain\Campaigns\Data;

/** Wynik rozstrzygnięcia slotu reklamowego dla warstwy prezentacji. */
final readonly class AdSlotView
{
    public const KIND_BANNER = 'banner';

    public const KIND_EXTERNAL = 'external';

    public function __construct(
        public string $slotCode,
        public string $slotName,
        public string $kind,
        public ?int $bannerId = null,
        public ?string $title = null,
        public ?string $imageUrl = null,
        public ?int $imageWidth = null,
        public ?int $imageHeight = null,
        public ?string $altText = null,
        public ?string $targetUrl = null,
        public ?string $externalHtml = null,
        public ?string $externalProvider = null,
    ) {}

    public function isBanner(): bool
    {
        return $this->kind === self::KIND_BANNER;
    }

    public function isExternal(): bool
    {
        return $this->kind === self::KIND_EXTERNAL;
    }
}
