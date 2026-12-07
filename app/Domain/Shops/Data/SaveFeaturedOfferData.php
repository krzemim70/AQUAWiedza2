<?php

namespace App\Domain\Shops\Data;

use App\Domain\Shops\Models\FeaturedOfferState;
use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\Models\FeaturedSource;
use DateTimeInterface;

/** Dane wejściowe akcji zapisu wyróżnienia „Promowane”. */
final readonly class SaveFeaturedOfferData
{
    public function __construct(
        public int $offerId,
        public FeaturedPlacement $placement,
        public DateTimeInterface $startsAt,
        public DateTimeInterface $endsAt,
        public int $priority = 0,
        public FeaturedOfferState $state = FeaturedOfferState::Active,
        public string $reason = '',
        public FeaturedSource $source = FeaturedSource::Admin,
    ) {}
}
