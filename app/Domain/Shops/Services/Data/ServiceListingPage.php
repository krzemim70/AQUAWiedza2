<?php

namespace App\Domain\Shops\Services\Data;

/** Stronicowany wynik publicznej listy usług (niezależny od warstwy HTTP). */
final readonly class ServiceListingPage
{
    /**
     * @param  list<PublicService>  $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $perPage,
        public int $currentPage,
        public int $lastPage,
    ) {}
}
