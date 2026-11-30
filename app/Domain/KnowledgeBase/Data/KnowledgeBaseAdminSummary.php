<?php

namespace App\Domain\KnowledgeBase\Data;

use Carbon\CarbonInterface;

/** Podsumowanie stanu zdjęć, partii katalogu i redakcji specyfikacji dla operatora. */
final readonly class KnowledgeBaseAdminSummary
{
    public function __construct(
        public int $unverifiedPhotos,
        public int $pendingBatches,
        public ?int $activeBatchId,
        public ?CarbonInterface $activeBatchAt,
        public int $draftSpecs = 0,
        public int $disabledSpecs = 0,
    ) {}

    public function pendingEditorialItems(): int
    {
        return $this->unverifiedPhotos + $this->draftSpecs + $this->disabledSpecs;
    }
}
