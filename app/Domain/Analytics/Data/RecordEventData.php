<?php

namespace App\Domain\Analytics\Data;

use App\Domain\Analytics\Models\AnalyticsChannel;
use Carbon\CarbonInterface;

/** Dane wejściowe rejestracji pojedynczego zdarzenia telemetrycznego. */
final readonly class RecordEventData
{
    /** @param  array<array-key, mixed>  $properties */
    public function __construct(
        public string $eventName,
        public string $sessionId,
        public AnalyticsChannel $channel,
        public bool $consentStatistics,
        public ?int $userId = null,
        public ?string $appVersion = null,
        public array $properties = [],
        public ?CarbonInterface $occurredAt = null,
    ) {}
}
