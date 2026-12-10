<?php

namespace App\Domain\Aquarium\Data;

use App\Domain\Advisor\Engine\Compatibility\CompatibilityReport;
use App\Domain\Advisor\Engine\Compatibility\Finding;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\KnowledgeBase\Models\Area;

/** Wynik symulacji zmian obsady na kopii planu w pamięci (bez zapisu do bazy). */
final readonly class PlanSimulationReport
{
    /**
     * @param  list<array{area: Area, catalog_id: string, name: string|null, quantity: int}>  $simulatedLines
     * @param  list<Finding>  $addedFindings
     * @param  list<Finding>  $resolvedFindings
     */
    public function __construct(
        public int $planId,
        public string $tankType,
        public TankBand $sizeBand,
        public ?int $liters,
        public ?TemperatureBand $tempBand,
        public ?PhBand $phBand,
        public bool $co2Dosing,
        public array $simulatedLines,
        public CompatibilityReport $baseline,
        public CompatibilityReport $simulated,
        public array $addedFindings,
        public array $resolvedFindings,
    ) {}
}
