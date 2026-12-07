<?php

namespace App\Domain\Advisor\Engine;

/** Wynik rekomendacji podobnego lub uzupełniającego rekordu z jawnym dowodem z bazy wiedzy. */
final readonly class RecommendedRecord
{
    /**
     * @param  list<Evidence>  $evidence
     */
    public function __construct(
        public CatalogArea $area,
        public string $id,
        public string $name,
        public ?string $latinName,
        public string $reason,
        public array $evidence,
        public int $score = 0,
    ) {}
}
