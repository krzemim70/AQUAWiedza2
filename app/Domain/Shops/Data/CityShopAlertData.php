<?php

namespace App\Domain\Shops\Data;

/** Dane wejściowe prośby o powiadomienie po pojawieniu się sklepu w mieście. */
final readonly class CityShopAlertData
{
    public function __construct(
        public string $city,
    ) {}
}
