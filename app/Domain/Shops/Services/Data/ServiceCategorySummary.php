<?php

namespace App\Domain\Shops\Services\Data;

use Illuminate\Support\Str;

/** Publiczne podsumowanie kategorii usług z liczbą aktywnych ofert i podkategoriami. */
final readonly class ServiceCategorySummary
{
    /**
     * @param  list<ServiceCategorySummary>  $children
     */
    public function __construct(
        public int $id,
        public ?int $parentId,
        public string $slug,
        public ?string $parentSlug,
        public string $name,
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
        return '/sklep/uslugi/'.$this->slug;
    }

    public function effectiveSeoTitle(): string
    {
        if ($this->seoTitle !== null && trim($this->seoTitle) !== '') {
            return trim($this->seoTitle);
        }

        return $this->name.' | Usługi | Aikwarium';
    }

    public function effectiveSeoDescription(): string
    {
        if ($this->seoDescription !== null && trim($this->seoDescription) !== '') {
            return trim($this->seoDescription);
        }

        if ($this->intro !== null && trim($this->intro) !== '') {
            return Str::limit(trim($this->intro), 160, '…', preserveWords: true);
        }

        return $this->name.': usługi akwarystyczne od zweryfikowanych firm w Aikwarium.';
    }

    /**
     * Identyfikatory tej kategorii oraz jej aktywnych podkategorii.
     *
     * @return list<int>
     */
    public function selfAndChildIds(): array
    {
        $ids = [$this->id];
        foreach ($this->children as $child) {
            $ids[] = $child->id;
        }

        return $ids;
    }
}
