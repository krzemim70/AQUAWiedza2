<?php

namespace App\Domain\KnowledgeBase\Data;

use App\Domain\KnowledgeBase\Models\Area;

final readonly class SaveCatalogEntryData
{
    /**
     * @param  array<string, string|list<string>|null>  $fields
     */
    public function __construct(
        public Area $area,
        public string $legacyId,
        public ?string $namePl = null,
        public ?string $nameLatin = null,
        public ?string $productName = null,
        public array $fields = [],
        public ?string $descriptionBody = null,
        public ?string $descriptionSourceRef = null,
    ) {}
}
