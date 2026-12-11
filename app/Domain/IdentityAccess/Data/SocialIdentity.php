<?php

namespace App\Domain\IdentityAccess\Data;

/** Tożsamość potwierdzona przez dostawcę (Google, Apple), niezależna od sposobu jej uzyskania. */
final readonly class SocialIdentity
{
    public function __construct(
        public string $provider,
        public string $id,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name = null,
    ) {}
}
