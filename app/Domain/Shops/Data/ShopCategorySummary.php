<?php

namespace App\Domain\Shops\Data;

use App\Domain\KnowledgeBase\Models\Area;
use Illuminate\Support\Str;

/** Publiczne podsumowanie kategorii sklepu z licznikiem ofert i aktywnymi podkategoriami. */
final readonly class ShopCategorySummary
{
    /**
     * @param  list<ShopCategorySummary>  $children
     */
    public function __construct(
        public int $id,
        public ?int $parentId,
        public string $slug,
        public ?string $parentSlug,
        public string $name,
        public Area $area,
        public ?string $filterColumn,
        public ?string $filterValue,
        public ?string $intro,
        public ?string $description,
        public ?string $seoTitle,
        public ?string $seoDescription,
        public int $sortOrder,
        public int $offerCount,
        public array $children = [],
    ) {}

    public function path(): string
    {
        if ($this->parentSlug !== null) {
            return '/sklep/'.$this->parentSlug.'/'.$this->slug;
        }

        return '/sklep/'.$this->slug;
    }

    public function effectiveSeoTitle(): string
    {
        if ($this->seoTitle !== null && trim($this->seoTitle) !== '') {
            return trim($this->seoTitle);
        }

        return $this->name.' | Sklep | Aikwarium';
    }

    public function effectiveSeoDescription(): string
    {
        if ($this->seoDescription !== null && trim($this->seoDescription) !== '') {
            return trim($this->seoDescription);
        }

        if ($this->intro !== null && trim($this->intro) !== '') {
            return Str::limit(trim($this->intro), 160, '…', preserveWords: true);
        }

        return $this->name.': oferty lokalnych sklepów akwarystycznych w Aikwarium.';
    }

    /** @return list<string> */
    public function filterValues(): array
    {
        if ($this->filterValue === null || trim($this->filterValue) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (string $v): string => trim($v), explode(';', $this->filterValue)),
            static fn (string $v): bool => $v !== '',
        ));
    }

    /** @param array<string, list<string>> $entryValues */
    public function matchesEntry(Area $area, array $entryValues): bool
    {
        if ($this->area !== $area) {
            return false;
        }

        $column = $this->filterColumn !== null ? trim($this->filterColumn) : '';
        $expected = $this->filterValues();
        if ($column === '' || $expected === []) {
            return true;
        }

        $actual = $entryValues[$column] ?? [];
        if ($actual === []) {
            return false;
        }

        $expectedFolded = array_map(static fn (string $v): string => mb_strtolower($v), $expected);
        foreach ($actual as $candidate) {
            if (in_array(mb_strtolower(trim($candidate)), $expectedFolded, true)) {
                return true;
            }
        }

        return false;
    }
}
