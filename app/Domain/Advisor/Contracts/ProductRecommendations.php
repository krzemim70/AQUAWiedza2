<?php

namespace App\Domain\Advisor\Contracts;

use App\Domain\Advisor\Engine\CatalogArea;
use App\Domain\Advisor\Engine\CatalogRecord;
use App\Domain\Advisor\Engine\ComplementaryRecords;
use App\Domain\Advisor\Engine\RecommendedRecord;
use App\Domain\Advisor\Engine\SimilarRecords;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;

/**
 * Kontrakt modułu Advisor dostarczający listy rekordów „Podobne” i „Przyda się” z dowodem Evidence.
 * Nie odpytuje bezpośrednio tabel bazy wiedzy; korzysta wyłącznie z kontraktu Catalog oraz czystych silników w Engine.
 */
class ProductRecommendations
{
    public function __construct(
        private Catalog $catalog,
        private Settings $settings,
        private SimilarRecords $similarRecords,
        private ComplementaryRecords $complementaryRecords,
    ) {}

    public function similarLimit(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['similar_limit'] ?? 4));
    }

    public function complementaryLimit(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ListingConfig);

        return max(1, (int) ($config['complementary_limit'] ?? 4));
    }

    /**
     * @return list<RecommendedRecord>
     */
    public function similarFor(Area $area, string $legacyId, ?int $limit = null): array
    {
        $batch = $this->catalog->activeBatchId();
        if ($batch === null) {
            return [];
        }

        $withDescriptions = $area === Area::Fauna;
        $entries = $this->catalog->snapshot($area, $batch, withDescriptions: $withDescriptions);
        $records = array_map(self::toRecord(...), $entries);

        $target = null;
        foreach ($records as $record) {
            if ($record->id === $legacyId) {
                $target = $record;
                break;
            }
        }

        if ($target === null) {
            return [];
        }

        return $this->similarRecords->find($target, $records, $limit ?? $this->similarLimit(), $batch);
    }

    /**
     * @return list<RecommendedRecord>
     */
    public function complementaryFor(Area $area, string $legacyId, ?int $limit = null): array
    {
        $batch = $this->catalog->activeBatchId();
        if ($batch === null) {
            return [];
        }

        $poolAreas = match ($area) {
            Area::Fauna => [Area::Care, Area::Equipment, Area::Flora],
            Area::Flora => [Area::Care, Area::Equipment, Area::Decorations],
            default => [],
        };

        if ($poolAreas === []) {
            return [];
        }

        $targetEntry = $this->catalog->find($area, $legacyId, $batch);
        if ($targetEntry === null) {
            return [];
        }

        $poolsByArea = [];
        foreach ($poolAreas as $poolArea) {
            $poolsByArea[$poolArea->value] = array_map(
                self::toRecord(...),
                $this->catalog->snapshot($poolArea, $batch),
            );
        }

        return $this->complementaryRecords->find(
            self::toRecord($targetEntry),
            $poolsByArea,
            $limit ?? $this->complementaryLimit(),
            $batch,
        );
    }

    private static function toRecord(CatalogEntry $entry): CatalogRecord
    {
        return new CatalogRecord(
            area: CatalogArea::from($entry->area->value),
            id: $entry->id,
            name: $entry->name,
            latinName: $entry->nameLatin,
            fields: $entry->fields,
            values: $entry->values,
            description: $entry->description,
        );
    }
}
