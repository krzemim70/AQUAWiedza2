<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Data\SaveFeaturedOfferData;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Domain\Shops\Models\FeaturedOfferState;
use App\Models\User;

/** Kończy aktywne wyróżnienie „Promowane” z zapisem powodu w dzienniku audytu. */
class EndFeaturedOffer
{
    public function __construct(private SaveFeaturedOffer $saveFeaturedOffer) {}

    public function handle(User $actor, FeaturedOffer $featured, string $reason): FeaturedOffer
    {
        return $this->saveFeaturedOffer->handle(
            $actor,
            new SaveFeaturedOfferData(
                offerId: $featured->offer_id,
                placement: $featured->placement,
                startsAt: $featured->starts_at,
                endsAt: $featured->ends_at,
                priority: $featured->priority,
                state: FeaturedOfferState::Ended,
                reason: $reason,
                source: $featured->source,
            ),
            $featured,
        );
    }
}
