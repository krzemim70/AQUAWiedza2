<?php

namespace App\Domain\Shops\Data;

/** Rodzaj pozycji prezentowanej na wspólnym kafelku katalogu sklepu. */
enum ListingKind: string
{
    case Product = 'product';
    case Service = 'service';
}
