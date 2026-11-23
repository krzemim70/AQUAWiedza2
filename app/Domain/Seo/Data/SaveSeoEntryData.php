<?php

namespace App\Domain\Seo\Data;

use App\Domain\KnowledgeBase\Models\Area;
use App\Models\User;

final readonly class SaveSeoEntryData
{
    public function __construct(
        public User $actor,
        public string $kind,
        public ?string $path,
        public ?Area $area,
        public ?string $legacyId,
        public string $title,
        public string $description,
        public string $reason,
    ) {}
}
