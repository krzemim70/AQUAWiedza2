<?php

namespace App\Domain\Shops\Data;

use DateTimeInterface;

/** Widok aktywnej prośby użytkownika o powiadomienie o nowym sklepie w mieście. */
final readonly class CityShopAlertSummary
{
    public function __construct(
        public int $id,
        public string $cityKey,
        public string $cityLabel,
        public DateTimeInterface $createdAt,
    ) {}
}
