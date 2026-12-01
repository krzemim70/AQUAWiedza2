<?php

namespace App\Domain\KnowledgeBase\Data;

use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use Carbon\CarbonInterface;

final readonly class ShopPhotoSubmissionData
{
    public function __construct(
        public int $shopId,
        public string $shopName,
        public string $termsVersion,
        public string $declarationText,
        public CarbonInterface $declaredAt,
        public ShopPhotoStatus $status,
        public ?string $description = null,
    ) {}
}
