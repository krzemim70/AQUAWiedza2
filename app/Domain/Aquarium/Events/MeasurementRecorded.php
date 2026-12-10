<?php

namespace App\Domain\Aquarium\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Zdarzenie zapisania nowego pomiaru wody w zbiorniku. */
class MeasurementRecorded implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $userId,
        public readonly int $tankId,
        public readonly int $measurementId,
        public readonly bool $isFirst,
    ) {}
}
