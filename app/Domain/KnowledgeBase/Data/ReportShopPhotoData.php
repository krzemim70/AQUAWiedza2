<?php

namespace App\Domain\KnowledgeBase\Data;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\PhotoReportReason;
use App\Models\User;

final readonly class ReportShopPhotoData
{
    public function __construct(
        public ?User $actor,
        public Area $area,
        public string $legacyId,
        public int $photoId,
        public PhotoReportReason $reason,
        public ?string $description = null,
    ) {}
}
