<?php

namespace App\Domain\Shops\Services\Data;

/** Rezultat wyszukania oferty usługi na potrzeby publicznej karty `/usluga/{id}-{slug}`. */
final readonly class ServiceLookupResult
{
    public function __construct(
        public ServiceLookupStatus $status,
        public ?PublicService $service = null,
    ) {}
}
