<?php

namespace App\Domain\IdentityAccess\Data;

/** Podsumowanie liczników kont i zgłoszeń sklepów dla pulpitu operatora. */
final readonly class IdentityOperatorCounts
{
    /**
     * @param  array<string, int>  $dailyRegistrations
     */
    public function __construct(
        public int $pendingShopApplications,
        public int $activeAccounts,
        public int $tankAccounts,
        public int $fishroomAccounts,
        public array $dailyRegistrations,
    ) {}
}
