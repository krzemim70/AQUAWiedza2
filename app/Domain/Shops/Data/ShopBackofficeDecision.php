<?php

namespace App\Domain\Shops\Data;

final readonly class ShopBackofficeDecision
{
    public function __construct(
        public bool $allowed,
        public string $reason,
        public ?string $message = null,
    ) {}
}
