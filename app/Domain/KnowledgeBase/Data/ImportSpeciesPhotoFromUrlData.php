<?php

namespace App\Domain\KnowledgeBase\Data;

use App\Domain\KnowledgeBase\Models\Record;
use App\Models\User;

final readonly class ImportSpeciesPhotoFromUrlData
{
    public function __construct(
        public User $actor,
        public Record $record,
        public string $imageUrl,
        public ?string $author = null,
        public ?string $licence = null,
        public ?string $sourceUrl = null,
        public bool $isTest = true,
        public ?ShopPhotoSubmissionData $shopSubmission = null,
    ) {}
}
