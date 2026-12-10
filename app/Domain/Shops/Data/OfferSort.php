<?php

namespace App\Domain\Shops\Data;

/** Kierunek sortowania list ofert i wyników wyszukiwarki. */
enum OfferSort: string
{
    case Relevance = 'trafnosc';
    case Nearest = 'najblizej';
    case PriceAsc = 'cena_rosnaco';
    case PriceDesc = 'cena_malejaco';
    case Newest = 'najnowsze';

    public function label(): string
    {
        return match ($this) {
            self::Relevance => 'Trafność',
            self::Nearest => 'Najbliżej',
            self::PriceAsc => 'Cena rosnąco',
            self::PriceDesc => 'Cena malejąco',
            self::Newest => 'Najnowsze',
        };
    }

    /** @return list<self> */
    public static function available(bool $hasCoordinates): array
    {
        if ($hasCoordinates) {
            return self::cases();
        }

        return array_values(array_filter(
            self::cases(),
            static fn (self $sort): bool => $sort !== self::Nearest,
        ));
    }
}
