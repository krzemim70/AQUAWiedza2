<?php

namespace App\Domain\IdentityAccess\Data;

use Carbon\CarbonInterface;

/** Stan jednorazowego okresu próbnego planu Pro bez karty dla konta użytkownika. */
final readonly class ProTrialStatus
{
    public function __construct(
        public bool $canStart,
        public bool $canCancel,
        public bool $active,
        public bool $used,
        public int $trialDays,
        public ?CarbonInterface $startedAt,
        public ?CarbonInterface $endsAt,
        public ?CarbonInterface $cancelledAt,
    ) {}
}
