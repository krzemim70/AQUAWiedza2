<?php

namespace App\Domain\Shops\Data;

final readonly class OrderMessageData
{
    public function __construct(
        public string $body,
    ) {}
}
