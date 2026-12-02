<?php

namespace App\Domain\KnowledgeBase\Data;

final readonly class SimulationFactData
{
    /**
     * @param  string|array{min: float, max: float}  $value
     * @param  array<string, mixed>  $conditions
     * @param  array<string, mixed>  $initial
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public int $id,
        public int $batchId,
        public string $subject,
        public string $feature,
        public string $period,
        public ?string $unit,
        public string|array $value,
        public array $conditions,
        public array $initial,
        public string $source,
        public string $quote,
        public string $revision,
        public array $labels,
    ) {}
}
