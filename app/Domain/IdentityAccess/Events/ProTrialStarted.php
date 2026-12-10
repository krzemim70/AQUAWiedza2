<?php

namespace App\Domain\IdentityAccess\Events;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Zdarzenie uruchomienia jednorazowego okresu próbnego planu Pro bez karty. */
class ProTrialStarted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $userId,
        public readonly int $trialDays,
        public readonly CarbonImmutable $endsAt,
    ) {}
}
