<?php

namespace App\Domain\KnowledgeBase\Contracts;

use App\Domain\KnowledgeBase\Data\KnowledgeBaseAdminSummary;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;

/** Odczyt stanu bazy wiedzy (zdjęcia, partie, specyfikacje) dla pulpitu operatora. */
class OperatorSummary
{
    public function get(): KnowledgeBaseAdminSummary
    {
        $activeBatch = Batch::query()->active()->first(['id', 'activated_at']);

        return new KnowledgeBaseAdminSummary(
            unverifiedPhotos: Photo::query()->where('verified', false)->count(),
            pendingBatches: Batch::query()->where('state', Batch::PENDING)->count(),
            activeBatchId: $activeBatch?->id,
            activeBatchAt: $activeBatch?->activated_at,
            draftSpecs: RecordSpec::query()->where('status', RecordSpecStatus::Draft->value)->count(),
            disabledSpecs: RecordSpec::query()->where('status', RecordSpecStatus::Disabled->value)->count(),
        );
    }
}
