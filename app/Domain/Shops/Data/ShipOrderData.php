<?php

namespace App\Domain\Shops\Data;

/** Dane przesyłki wpisywane przez sklep przy oznaczeniu zamówienia jako „Wysłane”. */
final readonly class ShipOrderData
{
    public function __construct(
        public string $carrier,
        public string $trackingNumber,
    ) {}
}
