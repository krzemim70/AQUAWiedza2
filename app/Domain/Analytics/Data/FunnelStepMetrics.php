<?php

namespace App\Domain\Analytics\Data;

use App\Domain\Analytics\Models\FunnelEvent;

/** Podsumowanie pojedynczego kroku lejka dla wybranego okresu. */
final readonly class FunnelStepMetrics
{
    public function __construct(
        public FunnelEvent $event,
        public int $totalSessions,
        public int $webSessions,
        public int $appSessions,
        public ?float $stepConversionPercent,
        public ?float $webConversionPercent,
        public ?float $appConversionPercent,
    ) {}
}
