<?php

namespace App\Domain\Notifications\Data;

/** Typowane wejście do rejestracji tokenu push urządzenia mobilnego. */
final readonly class MobilePushDeviceData
{
    public function __construct(
        public string $expoToken,
        public string $platform,
        public string $deviceName,
        public ?int $personalAccessTokenId = null,
    ) {}
}
