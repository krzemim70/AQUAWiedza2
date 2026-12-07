<?php

namespace App\Domain\Shops\Services\Data;

final readonly class ServiceRequestMessageData
{
    public function __construct(
        public string $body,
    ) {}
}
