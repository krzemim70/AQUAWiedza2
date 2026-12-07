<?php

namespace App\Domain\Shops\Services\Data;

/** Wynik wyszukania strony pojedynczej usługi pod kątem kodów 200/301, 410 i 404. */
enum ServiceLookupStatus: string
{
    case Active = 'active';
    case Gone = 'gone';
    case NotFound = 'not_found';
}
