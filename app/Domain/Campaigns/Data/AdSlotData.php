<?php

namespace App\Domain\Campaigns\Data;

use App\Domain\Campaigns\Models\AdSlotMode;

/** Wejście formularza edycji slotu reklamowego. */
final readonly class AdSlotData
{
    public function __construct(
        public AdSlotMode $mode,
        public bool $active,
        public ?string $externalHtml = null,
        public ?string $externalProvider = null,
        public ?string $name = null,
    ) {}
}
