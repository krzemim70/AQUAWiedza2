<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;

/** Dane zapisu kategorii sklepu niezależne od warstwy HTTP i Filament. */
final readonly class SaveShopCategoryData
{
    public function __construct(
        public ?int $parentId,
        public string $slug,
        public string $name,
        public Area $area,
        public ?string $filterColumn = null,
        public ?string $filterValue = null,
        public ?string $intro = null,
        public ?string $description = null,
        public ?string $seoTitle = null,
        public ?string $seoDescription = null,
        public int $sortOrder = 0,
        public bool $active = true,
    ) {}
}
