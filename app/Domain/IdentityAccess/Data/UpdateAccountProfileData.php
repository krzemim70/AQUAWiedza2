<?php

namespace App\Domain\IdentityAccess\Data;

final readonly class UpdateAccountProfileData
{
    public function __construct(
        public bool $hasName = false,
        public ?string $name = null,
        public bool $hasCity = false,
        public ?string $city = null,
    ) {}
}
