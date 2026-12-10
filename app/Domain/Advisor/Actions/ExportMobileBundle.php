<?php

namespace App\Domain\Advisor\Actions;

use App\Domain\Advisor\CatalogSynonyms;
use App\Domain\Advisor\Data\MobileBundleData;
use App\Domain\Advisor\Engine\Co2Need;
use App\Domain\Advisor\Engine\Compatibility\Check;
use App\Domain\Advisor\Engine\FaunaRecord;
use App\Domain\Advisor\Engine\FishBand;
use App\Domain\Advisor\Engine\FloraRecord;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\Temperament;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Advisor\Engine\WaterHints\DescriptionRange;
use App\Domain\Advisor\Engine\WaterHints\Range;
use App\Domain\Advisor\Engine\Zone;
use App\Domain\Advisor\FaunaPool;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Data\StructuredSpec;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;

/**
 * Buduje wersjonowaną paczkę JSON bazy wiedzy dla trybu offline aplikacji mobilnej.
 * Dołącza wyłącznie rekordy aktywnej partii, publicznie dopuszczone miniatury, słownik synonimów
 * oraz wyłącznie zweryfikowane specyfikacje `RecordSpec` (nigdy szkice ani wyłączone).
 */
class ExportMobileBundle
{
    public const VARIANT_BASIC = 'basic';

    public const VARIANT_FULL = 'full';

    /** @var list<string> */
    private const DEFAULT_TANK_TYPES = [
        'Nano / Krewetkarium',
        'Ogólne / Towarzyskie',
        'Roślinne',
        'Biotop Twardowodny (Malawi/Tanganika)',
        'Specjalistyczne',
    ];

    public function __construct(
        private Catalog $catalog,
        private FaunaPool $fauna,
        private StructuredSpecs $structuredSpecs,
        private CatalogSynonyms $synonyms,
        private Settings $settings,
    ) {}

    /** @return array<string, mixed> */
    public function relevantSettings(): array
    {
        return [
            SettingKey::CompatSeverity->value => $this->settings->get(SettingKey::CompatSeverity),
            SettingKey::CalculatorLimits->value => $this->settings->get(SettingKey::CalculatorLimits),
            SettingKey::FitThresholds->value => $this->settings->get(SettingKey::FitThresholds),
            SettingKey::SearchMinChars->value => $this->settings->get(SettingKey::SearchMinChars),
            SettingKey::ShowTestPhotos->value => $this->settings->get(SettingKey::ShowTestPhotos),
        ];
    }

    /** Podpis źródeł używany jako klucz pamięci podręcznej paczki. */
    public function sourceSignature(bool $full = false, ?int $batchId = null): string
    {
        $activeBatchId = $this->catalog->activeBatchId();
        $resolvedBatchId = $batchId ?? $activeBatchId;
        $variant = $full ? self::VARIANT_FULL : self::VARIANT_BASIC;

        $catalogSig = $resolvedBatchId === null
            ? 'empty'
            : ($resolvedBatchId === $activeBatchId
                ? ($this->catalog->contentSignature() ?? (string) $resolvedBatchId)
                : (string) $resolvedBatchId);

        $specsSig = $this->structuredSpecs->verifiedSignature();
        $settingsJson = json_encode($this->relevantSettings(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', implode('|', [$variant, $catalogSig, $specsSig, $settingsJson]));
    }

    public function handle(bool $full = false, ?int $batchId = null): MobileBundleData
    {
        $activeBatchId = $this->catalog->activeBatchId();
        $resolvedBatchId = $batchId ?? $activeBatchId;
        $variant = $full ? self::VARIANT_FULL : self::VARIANT_BASIC;

        $faunaEntries = $resolvedBatchId === null
            ? []
            : $this->catalog->snapshot(Area::Fauna, $resolvedBatchId, withDescriptions: true);
        $faunaRecords = $resolvedBatchId === null
            ? []
            : $this->fauna->records($resolvedBatchId, withDescriptions: true);
        $floraEntries = $resolvedBatchId === null
            ? []
            : $this->catalog->snapshot(Area::Flora, $resolvedBatchId, withDescriptions: $full);
        $equipmentEntries = $resolvedBatchId === null
            ? []
            : $this->catalog->snapshot(Area::Equipment, $resolvedBatchId);
        $careEntries = $resolvedBatchId === null
            ? []
            : $this->catalog->snapshot(Area::Care, $resolvedBatchId);

        $tankTypes = $this->collectTankTypes($faunaRecords, $floraEntries, $equipmentEntries);
        $tankTypeIndex = array_flip($tankTypes);

        $faunaThumbs = $this->catalog->thumbnailPhotos(Area::Fauna, array_map(fn (FaunaRecord $r): string => $r->id, $faunaRecords), $resolvedBatchId);
        $floraThumbs = $this->catalog->thumbnailPhotos(Area::Flora, array_map(fn (CatalogEntry $e): string => $e->id, $floraEntries), $resolvedBatchId);
        $equipmentThumbs = $this->catalog->thumbnailPhotos(Area::Equipment, array_map(fn (CatalogEntry $e): string => $e->id, $equipmentEntries), $resolvedBatchId);
        $careThumbs = $this->catalog->thumbnailPhotos(Area::Care, array_map(fn (CatalogEntry $e): string => $e->id, $careEntries), $resolvedBatchId);

        // StructuredSpecs zwraca wyłącznie zweryfikowane RecordSpec (status = verified).
        $faunaSpecs = $this->structuredSpecs->forArea(Area::Fauna);
        $floraSpecs = $this->structuredSpecs->forArea(Area::Flora);
        $equipmentSpecs = $this->structuredSpecs->forArea(Area::Equipment);
        $careSpecs = $this->structuredSpecs->forArea(Area::Care);

        $allEntries = [...$faunaEntries, ...$floraEntries, ...$equipmentEntries, ...$careEntries];
        $synonyms = $this->synonyms->buildDictionary($allEntries);

        $content = [
            'variant' => $variant,
            'batch_id' => $resolvedBatchId,
            'dicts' => $this->dicts($tankTypes),
            'rules' => $this->rules(),
            'fauna' => array_map(
                fn (FaunaRecord $record): array => $this->exportFauna(
                    $record,
                    $faunaThumbs[$record->id] ?? null,
                    $faunaSpecs[$record->id] ?? null,
                    $tankTypeIndex,
                    $full,
                ),
                $faunaRecords,
            ),
            'flora' => array_map(
                fn (CatalogEntry $entry): array => $this->exportFlora(
                    $entry,
                    $floraThumbs[$entry->id] ?? null,
                    $floraSpecs[$entry->id] ?? null,
                    $tankTypeIndex,
                    $full,
                ),
                $floraEntries,
            ),
            'equipment' => array_map(
                fn (CatalogEntry $entry): array => $this->exportEquipment(
                    $entry,
                    $equipmentThumbs[$entry->id] ?? null,
                    $equipmentSpecs[$entry->id] ?? null,
                    $tankTypeIndex,
                    $full,
                ),
                $equipmentEntries,
            ),
            'care' => array_map(
                fn (CatalogEntry $entry): array => $this->exportCare(
                    $entry,
                    $careThumbs[$entry->id] ?? null,
                    $careSpecs[$entry->id] ?? null,
                    $full,
                ),
                $careEntries,
            ),
            'synonyms' => (object) $synonyms,
        ];

        $contentJson = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sha256 = hash('sha256', $contentJson);
        $version = ($resolvedBatchId !== null ? $resolvedBatchId.'-' : 'empty-').substr($sha256, 0, 12);
        $generatedAt = ($this->catalog->activatedAt() ?? now())->copy()->utc()->format('Y-m-d\TH:i:s\Z');

        $payload = [
            'version' => $version,
            'sha256' => $sha256,
            'generated_at' => $generatedAt,
            ...$content,
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new MobileBundleData(
            version: $version,
            variant: $variant,
            batchId: $resolvedBatchId,
            sha256: $sha256,
            sizeBytes: strlen($json),
            generatedAt: $generatedAt,
            json: $json,
        );
    }

    /**
     * @param  list<string>  $tankTypes
     * @return array<string, mixed>
     */
    private function dicts(array $tankTypes): array
    {
        return [
            'tank_bands' => array_map(static fn (TankBand $band): array => [
                'code' => $band->value,
                'index' => $band->index(),
                'label' => $band->label(),
                'volume' => $band->volume(),
            ], TankBand::cases()),
            'fish_bands' => array_map(static fn (FishBand $band): string => $band->label(), FishBand::cases()),
            'temp_bands' => array_map(static fn (TemperatureBand $band): array => [
                'code' => $band->value,
                'index' => $band->index(),
                'label' => $band->label(),
                'range_label' => Range::forBand($band)->label(' °C'),
            ], TemperatureBand::cases()),
            'ph_bands' => array_map(static fn (PhBand $band): array => [
                'code' => $band->value,
                'index' => $band->index(),
                'label' => $band->label(),
            ], PhBand::cases()),
            'temperaments' => array_map(static fn (Temperament $t): string => $t->label(), Temperament::cases()),
            'zones' => array_map(static fn (Zone $z): string => $z->label(), Zone::cases()),
            'co2_needs' => array_map(static fn (Co2Need $c): string => $c->label(), Co2Need::cases()),
            'tank_types' => $tankTypes,
        ];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $rawThresholds = $this->settings->get(SettingKey::FitThresholds);
        $fitThresholds = is_array($rawThresholds) ? array_values(array_map('intval', $rawThresholds)) : [50, 70, 85];

        $rawSeverity = $this->settings->get(SettingKey::CompatSeverity);
        $compatSeverity = is_array($rawSeverity) ? $rawSeverity : [];

        return [
            'fit_thresholds' => $fitThresholds,
            'search_min_chars' => (int) $this->settings->get(SettingKey::SearchMinChars),
            'compat_severity' => $compatSeverity,
            'compat_checks' => array_map(static fn (Check $check): string => $check->value, Check::cases()),
        ];
    }

    /**
     * @param  list<FaunaRecord>  $fauna
     * @param  list<CatalogEntry>  $flora
     * @param  list<CatalogEntry>  $equipment
     * @return list<string>
     */
    private function collectTankTypes(array $fauna, array $flora, array $equipment): array
    {
        $types = self::DEFAULT_TANK_TYPES;
        $known = array_flip($types);
        $lists = [];

        foreach ($fauna as $record) {
            $lists[] = $record->tankTypes;
        }
        foreach ($flora as $entry) {
            $lists[] = $entry->values['TypAkwarium'] ?? [];
        }
        foreach ($equipment as $entry) {
            $lists[] = $entry->values['TypAkwarium'] ?? [];
        }

        foreach ($lists as $values) {
            foreach ($values as $value) {
                if ($value !== '' && $value !== 'Wszystkie' && ! isset($known[$value])) {
                    $known[$value] = count($types);
                    $types[] = $value;
                }
            }
        }

        return $types;
    }

    /**
     * @param  array{url: string, is_test: bool, shop_name: string|null}|null  $thumb
     * @param  array<string, int>  $tankTypeIndex
     * @return array<string, mixed>
     */
    private function exportFauna(
        FaunaRecord $record,
        ?array $thumb,
        ?StructuredSpec $spec,
        array $tankTypeIndex,
        bool $full,
    ): array {
        $payload = [
            'id' => $record->id,
            'name' => $record->name,
            'latin' => $record->latinName !== '' ? $record->latinName : null,
            'kind' => $record->kind,
            'size' => $record->size?->index(),
            'temp' => $record->temperature?->index(),
            'ph' => array_map(static fn (PhBand $b): int => $b->index(), $record->ph),
            'tank_sizes' => array_map(static fn (TankBand $b): int => $b->index(), $record->tankSizes),
            'tank_types' => $this->mapTankTypes($record->tankTypes, $tankTypeIndex),
            'temperament' => $record->temperament?->index(),
            'zone' => $record->zone?->index(),
            'any_size' => $record->anyTankSize,
            'any_type' => in_array('Wszystkie', $record->tankTypes, true),
            'unknown_ph' => $record->hasUnknownPhBand,
            'thumb' => $thumb['url'] ?? null,
            'spec' => $this->formatSpec($spec),
        ];

        $discrepancies = $this->faunaDiscrepancies($record);
        if ($discrepancies !== []) {
            $payload['discrepancies'] = $discrepancies;
        }

        if ($full) {
            $desc = trim((string) $record->description);
            $payload['description'] = $desc !== '' ? $desc : null;
        }

        return $payload;
    }

    /**
     * @param  array{url: string, is_test: bool, shop_name: string|null}|null  $thumb
     * @param  array<string, int>  $tankTypeIndex
     * @return array<string, mixed>
     */
    private function exportFlora(
        CatalogEntry $entry,
        ?array $thumb,
        ?StructuredSpec $spec,
        array $tankTypeIndex,
        bool $full,
    ): array {
        $record = new FloraRecord(
            $entry->id,
            $entry->name,
            (string) $entry->nameLatin,
            Co2Need::fromLabel($entry->fields['CO2'] ?? null),
            array_values(array_filter(array_map(TankBand::fromLabel(...), $entry->values['WielkośćAkwarium'] ?? []))),
            in_array('Wszystkie', $entry->values['WielkośćAkwarium'] ?? [], true),
            $entry->values['TypAkwarium'] ?? [],
        );

        $payload = [
            'id' => $record->id,
            'name' => $record->name,
            'latin' => $record->latinName !== '' ? $record->latinName : null,
            'co2' => $record->co2?->index(),
            'tank_sizes' => array_map(static fn (TankBand $b): int => $b->index(), $record->tankSizes),
            'tank_types' => $this->mapTankTypes($record->tankTypes, $tankTypeIndex),
            'any_size' => $record->anyTankSize,
            'any_type' => in_array('Wszystkie', $record->tankTypes, true),
            'difficulty' => trim($entry->fields['Trudność'] ?? '') ?: null,
            'plant_zone' => trim($entry->fields['Strefa'] ?? '') ?: null,
            'plant_size' => trim($entry->fields['Wielkość'] ?? '') ?: null,
            'thumb' => $thumb['url'] ?? null,
            'spec' => $this->formatSpec($spec),
        ];

        if ($full) {
            $desc = trim((string) $entry->description);
            $payload['description'] = $desc !== '' ? $desc : null;
        }

        return $payload;
    }

    /**
     * @param  array{url: string, is_test: bool, shop_name: string|null}|null  $thumb
     * @param  array<string, int>  $tankTypeIndex
     * @return array<string, mixed>
     */
    private function exportEquipment(
        CatalogEntry $entry,
        ?array $thumb,
        ?StructuredSpec $spec,
        array $tankTypeIndex,
        bool $full,
    ): array {
        $sizes = $entry->values['WielkośćAkwarium'] ?? [];
        $types = $entry->values['TypAkwarium'] ?? [];

        $payload = [
            'id' => $entry->id,
            'name' => $entry->name,
            'category' => trim($entry->fields['kategoria_glowna'] ?? '') ?: null,
            'kind' => trim($entry->fields['rodzaj'] ?? '') ?: null,
            'producer' => trim($entry->fields['producent'] ?? '') ?: null,
            'brand' => trim($entry->fields['Marka'] ?? '') ?: null,
            'level' => trim($entry->fields['Poziom_doświadczenia'] ?? '') ?: null,
            'tank_sizes' => array_values(array_map(
                static fn (TankBand $b): int => $b->index(),
                array_filter(array_map(TankBand::fromLabel(...), $sizes)),
            )),
            'tank_types' => $this->mapTankTypes($types, $tankTypeIndex),
            'any_size' => in_array('Wszystkie', $sizes, true),
            'any_type' => in_array('Wszystkie', $types, true),
            'thumb' => $thumb['url'] ?? null,
            'spec' => $this->formatSpec($spec),
        ];

        if ($full) {
            $desc = trim($entry->fields['opis_krotki'] ?? '');
            $payload['description'] = $desc !== '' ? $desc : null;
        }

        return $payload;
    }

    /**
     * @param  array{url: string, is_test: bool, shop_name: string|null}|null  $thumb
     * @return array<string, mixed>
     */
    private function exportCare(
        CatalogEntry $entry,
        ?array $thumb,
        ?StructuredSpec $spec,
        bool $full,
    ): array {
        $payload = [
            'id' => $entry->id,
            'name' => $entry->name,
            'producer' => trim($entry->fields['producent'] ?? '') ?: null,
            'brand' => trim($entry->fields['Marka'] ?? '') ?: null,
            'task_category' => trim($entry->fields['kategoria_zadania'] ?? '') ?: null,
            'task_kind' => trim($entry->fields['rodzaj_zadania'] ?? '') ?: null,
            'domain' => trim($entry->fields['obszar'] ?? '') ?: null,
            'thumb' => $thumb['url'] ?? null,
            'spec' => $this->formatSpec($spec),
        ];

        if ($full) {
            $desc = trim($entry->fields['opis'] ?? '');
            $payload['description'] = $desc !== '' ? $desc : null;
        }

        return $payload;
    }

    /** @return array<string, mixed>|null */
    private function formatSpec(?StructuredSpec $spec): ?array
    {
        if ($spec === null) {
            return null;
        }

        return [
            'ean' => $spec->ean,
            'source_kind' => $spec->sourceKind->value,
            'source_kind_label' => $spec->sourceKind->label(),
            'source_ref' => $spec->sourceRef,
            'evidence_quote' => $spec->evidenceQuote,
            'attributes' => $spec->attributes,
            'verified_at' => $spec->verifiedAt?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    /** @return list<array{column: string, band_range: string, excerpt: string}> */
    private function faunaDiscrepancies(FaunaRecord $record): array
    {
        if ($record->description === null || $record->description === '') {
            return [];
        }

        $discrepancies = [];

        if (count($record->ph) === 1 && ! $record->hasUnknownPhBand) {
            $range = Range::forBand($record->ph[0]);
            $described = DescriptionRange::extract($record->description, true);
            if ($described !== null && ! $range->hasBounds($described[1], $described[2])) {
                $discrepancies[] = [
                    'column' => 'pH',
                    'band_range' => $range->label(''),
                    'excerpt' => $described[0],
                ];
            }
        }

        if ($record->temperature !== null) {
            $range = Range::forBand($record->temperature);
            $described = DescriptionRange::extract($record->description, false);
            if ($described !== null && ! $range->hasBounds($described[1], $described[2])) {
                $discrepancies[] = [
                    'column' => 'Temperatura',
                    'band_range' => $range->label(' °C'),
                    'excerpt' => $described[0],
                ];
            }
        }

        return $discrepancies;
    }

    /**
     * @param  list<string>  $labels
     * @param  array<string, int>  $tankTypeIndex
     * @return list<int>
     */
    private function mapTankTypes(array $labels, array $tankTypeIndex): array
    {
        $indices = [];
        foreach ($labels as $label) {
            if ($label !== 'Wszystkie' && isset($tankTypeIndex[$label])) {
                $indices[] = $tankTypeIndex[$label];
            }
        }

        return $indices;
    }
}
