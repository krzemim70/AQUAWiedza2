<?php

namespace App\Domain\Advisor\Actions;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\EanNumber;

/** „Znajdź produkt”: wyszukanie rekordu po kodzie EAN/UPC, nazwie lub pełnym ID (limity z ustawień), trafienia po etykiecie. */
class FindProduct
{
    public function __construct(
        private Catalog $catalog,
        private ?PublicOffers $publicOffers = null,
        private ?StructuredSpecs $structuredSpecs = null,
    ) {}

    /**
     * @param  list<Area>|null  $areas
     * @return list<CatalogEntry>
     */
    public function handle(string $phrase, ?int $batch = null, ?array $areas = null, bool $applyLimit = true, ?int $limit = null): array
    {
        $trimmed = trim($phrase);
        if (EanNumber::isValidBarcode($trimmed)) {
            $hits = $this->findByBarcode($trimmed, $batch);
            if ($areas !== null) {
                $hits = array_values(array_filter($hits, static fn (CatalogEntry $entry): bool => in_array($entry->area, $areas, true)));
            }
        } else {
            $hits = $this->catalog->search($phrase, $areas ?? [Area::Fauna, Area::Flora, Area::Equipment, Area::Care], $batch, $applyLimit, $limit);
        }

        usort($hits, fn (CatalogEntry $a, CatalogEntry $b) => [Catalog::fold($a->name), $a->id] <=> [Catalog::fold($b->name), $b->id]);

        return $hits;
    }

    /** @return list<CatalogEntry> */
    private function findByBarcode(string $code, ?int $batch): array
    {
        $offers = ($this->publicOffers ?? app(PublicOffers::class))->forEan($code);
        $specs = ($this->structuredSpecs ?? app(StructuredSpecs::class))->findByEan($code);

        /** @var array<string, array{area: Area, id: string}> $keys */
        $keys = [];
        foreach ($offers as $offer) {
            $keys[$offer->area->value.':'.$offer->legacyId] = ['area' => $offer->area, 'id' => $offer->legacyId];
        }
        foreach ($specs as $spec) {
            $keys[$spec->area->value.':'.$spec->id] = ['area' => $spec->area, 'id' => $spec->id];
        }

        $hits = [];
        foreach ($keys as $item) {
            $entry = $this->catalog->find($item['area'], $item['id'], $batch);
            if ($entry !== null) {
                $hits[] = $entry;
            }
        }

        return $hits;
    }
}
