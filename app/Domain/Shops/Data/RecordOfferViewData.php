<?php

namespace App\Domain\Shops\Data;

use App\Models\User;

/** Dane wejściowe dla anonimowego zliczenia wyświetlenia karty oferty. */
final readonly class RecordOfferViewData
{
    public function __construct(
        public int $offerId,
        public int $shopId,
        public ?string $userAgent,
        public ?User $viewer = null,
        public bool $alreadyCountedInSession = false,
    ) {}
}
