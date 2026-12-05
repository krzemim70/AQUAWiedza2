<?php

namespace App\Domain\Advisor\Data;

/** Wynik publicznej wyszukiwarki katalogu (fraza tekstowa lub kod kreskowy EAN-13/EAN-8/UPC-A). */
final readonly class CatalogSearchResult
{
    /**
     * @param  list<CatalogSearchHit>  $hits
     */
    public function __construct(
        public string $query,
        public bool $isBarcode,
        public bool $tooShort,
        public int $minChars,
        public array $hits,
    ) {}
}
