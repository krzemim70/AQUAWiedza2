<?php

namespace App\Domain\Shops\Services\Data;

final readonly class ServiceCategoryData
{
    public function __construct(
        public string $name,
        public string $slug = '',
        public ?int $parentId = null,
        public ?string $intro = null,
        public ?string $description = null,
        public ?string $seoTitle = null,
        public ?string $seoDescription = null,
        public int $sortOrder = 0,
        public bool $active = true,
    ) {}
}
