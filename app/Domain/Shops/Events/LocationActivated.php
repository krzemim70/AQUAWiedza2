<?php

namespace App\Domain\Shops\Events;

/** Zdarzenie domenowe: czynna placówka aktywnego sklepu stała się dostępna w danym mieście (po zatwierdzeniu transakcji). */
final readonly class LocationActivated
{
    public function __construct(
        public int $shopId,
        public string $shopName,
        public string $shopSlug,
        public int $locationId,
        public string $city,
        public string $cityKey,
    ) {}
}
