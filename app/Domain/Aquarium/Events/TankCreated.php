<?php

namespace App\Domain\Aquarium\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Zdarzenie utworzenia zbiornika przez użytkownika. */
class TankCreated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $userId,
        public readonly int $tankId,
        public readonly bool $isFirst,
    ) {}
}
