<?php

namespace App\Domain\Shops\Data;

use App\Models\User;

/** Parametry doboru propozycji z tej samej placówki do uzupełnienia koszyka. */
final readonly class SuggestCartAdditionsData
{
    /**
     * @param  list<int>  $excludeOfferIds
     */
    public function __construct(
        public User $user,
        public int $shopId,
        public int $locationId,
        public int $subtotalGrosze,
        public array $excludeOfferIds = [],
        public ?int $limit = null,
        public string $context = 'modal',
    ) {}
}
