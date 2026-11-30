<?php

namespace App\Domain\KnowledgeBase\Data;

use App\Domain\KnowledgeBase\Models\Record;
use App\Models\User;

final readonly class SubmitShopPhotoData
{
    public function __construct(
        public User $actor,
        public int $shopId,
        public Record $record,
        public string $sourceType = 'file',
        public ?string $filePath = null,
        public ?string $imageUrl = null,
        public ?string $author = null,
        public ?string $description = null,
        public bool $declarationAccepted = false,
    ) {}
}
