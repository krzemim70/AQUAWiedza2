<?php

namespace App\Domain\IdentityAccess\Data;

use Laravel\Sanctum\PersonalAccessToken;

final readonly class IssuedMobileToken
{
    public function __construct(
        public PersonalAccessToken $token,
        public string $plainTextToken,
        public MobileDeviceData $device,
    ) {}
}
