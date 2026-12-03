<?php

namespace App\Domain\Shops\Data;

use Laravel\Sanctum\PersonalAccessToken;

/** Wynik jednorazowego utworzenia tokenu API sklepu (`plainTextToken` nie jest przechowywany w bazie). */
final readonly class CreatedShopApiToken
{
    public function __construct(
        public PersonalAccessToken $token,
        public string $plainTextToken,
    ) {}
}
