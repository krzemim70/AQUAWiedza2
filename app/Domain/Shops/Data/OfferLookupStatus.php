<?php

namespace App\Domain\Shops\Data;

/** Wynik wyszukania karty pojedynczej oferty pod kątem kodów 200/301, 410 i 404. */
enum OfferLookupStatus: string
{
    case Active = 'active';
    case Gone = 'gone';
    case NotFound = 'not_found';
}
