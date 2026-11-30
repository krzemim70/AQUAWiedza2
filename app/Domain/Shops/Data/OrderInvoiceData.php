<?php

namespace App\Domain\Shops\Data;

final readonly class OrderInvoiceData
{
    public function __construct(
        public string $buyerNip,
        public string $companyName,
        public string $address,
    ) {}
}
