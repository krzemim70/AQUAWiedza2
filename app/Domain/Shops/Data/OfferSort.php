<?php

namespace App\Domain\Shops\Data;

/** Kierunek sortowania list ofert i wyników wyszukiwarki. */
enum OfferSort: string
{
    case Relevance = 'trafnosc';
    case PriceAsc = 'cena_rosnaco';
    case PriceDesc = 'cena_malejaco';
    case Newest = 'najnowsze';

    public function label(): string
    {
        return match ($this) {
            self::Relevance => 'Trafność',
            self::PriceAsc => 'Cena rosnąco',
            self::PriceDesc => 'Cena malejąco',
            self::Newest => 'Najnowsze',
        };
    }
}
