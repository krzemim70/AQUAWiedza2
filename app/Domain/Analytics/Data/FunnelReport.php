<?php

namespace App\Domain\Analytics\Data;

use App\Domain\Analytics\Models\AnalyticsChannel;
use Carbon\CarbonInterface;

/** Zestawienie lejka konwersji dla panelu administratora. */
final readonly class FunnelReport
{
    /** @param  list<FunnelStepMetrics>  $steps */
    public function __construct(
        public int $days,
        public ?AnalyticsChannel $channel,
        public CarbonInterface $since,
        public CarbonInterface $until,
        public int $totalEvents,
        public int $webEvents,
        public int $appEvents,
        public array $steps,
    ) {}
}
