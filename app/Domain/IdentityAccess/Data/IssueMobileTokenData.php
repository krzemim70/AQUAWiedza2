<?php

namespace App\Domain\IdentityAccess\Data;

use App\Models\User;

final readonly class IssueMobileTokenData
{
    public function __construct(
        public User $user,
        public string $deviceName,
    ) {}
}
