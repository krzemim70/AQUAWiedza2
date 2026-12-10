<?php

namespace App\Domain\KnowledgeBase\Contracts;

use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Data\SimulationFactData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SimulationFact;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Odczyt aktywnego katalogu dla innych modułów. Bez aktywnej partii zwraca puste wyniki. */
class Catalog
{
    public function __construct(private Settings $settings) {}

    /** Data aktywacji aktywnej partii (null, gdy nie ma żadnej). */
    public function activatedAt(): ?CarbonInterface
    {
        return Batch::query()->active()->first(['activated_at'])?->activated_at;
    }

    /** Id aktywnej partii (null, gdy nie ma żadnej). */
    public function activeBatchId(): ?int
    {
        return Batch::query()->active()->value('id');
    }

    /** Lekki podpis aktywnej partii i widocznych zdjęć (null, gdy brak aktywnej partii). */
    public function contentSignature(): ?string
    {
        $batch = Batch::query()->active()->first(['id', 'activated_at']);
        if ($batch === null) {
            return null;
        }

        $showTest = $this->showTestPhotos();
        $photos = Photo::query()->publiclyVisible($showTest);

        $photoCount = (clone $photos)->count();
        $maxPhotoUpdatedAt = (clone $photos)->max('updated_at');

        $assets = DB::table('asset_provenance')->where('verified', true)->orderBy('id')->pluck('revision');

        return sprintf(
            '%d:%d:%d:%d:%s:%s',
            $batch->id,
            $batch->activated_at?->getTimestamp() ?? 0,
            $showTest ? 1 : 0,
            $photoCount,
            is_scalar($maxPhotoUpdatedAt) ? (string) $maxPhotoUpdatedAt : '',
            hash('sha256', $assets->implode('|')),
        );
    }

    /**
     * Rekordy obszaru z aktywnej (lub wskazanej) partii w kolejności pliku, bez zdjęć.
     *
     * @param  list<string>|null  $ids
     * @return list<CatalogEntry>
     */
    public function snapshot(Area $area, ?int $batch = null, ?array $ids = null, bool $withDescriptions = false): array
    {
        return Entry::query()->inBatch($batch)->with('record')
            ->whereHas('record', fn ($q) => $q->where('area', $area->value)->when($ids !== null, fn ($q) => $q->whereIn('legacy_id', $ids ?? [])))
            ->when($withDescriptions, fn ($q) => $q->with('description'))
            ->orderBy('position')->get()
            ->map(fn (Entry $e) => $this->dto($e, withDescription: $withDescriptions))->all();
    }

    /** @return array<string, array<string, array<string, mixed>>> Zatwierdzone pliki według ID i rodzaju. */
    public function visualAssets(int $batch): array
    {
        $rows = DB::table('asset_provenance as a')
            ->join('catalog_records as r', 'r.id', '=', 'a.record_id')
            ->join('catalog_entries as e', 'e.record_id', '=', 'r.id')
            ->where('a.verified', true)->where('e.batch_id', $batch)
            ->orderBy('a.id')->get(['a.*', 'r.legacy_id']);
        $assets = [];
        foreach ($rows as $row) {
            $assets[$row->legacy_id][$row->kind] = [
                'url' => '/storage/'.$row->path.'?v='.$row->revision,
                'scaleCm' => $row->scale_cm === null ? null : (float) $row->scale_cm,
                'licence' => $row->licence,
                'attributionRequired' => (bool) $row->attribution_required,
                'author' => $row->author,
                'source' => $row->source,
            ];
        }

        return $assets;
    }

    /** @return list<SimulationFactData> */
    public function simulationFacts(int $batch): array
    {
        if ($this->settings->get(SettingKey::CreatorSimulation) !== true) {
            return [];
        }

        return SimulationFact::query()
            ->where('batch_id', $batch)
            ->whereIn('batch_id', Batch::query()->whereIn('state', [Batch::ACTIVE, Batch::SUPERSEDED])->select('id'))
            ->where('status', RecordSpecStatus::Verified)
            ->whereNotNull('verified_at')
            ->with('entry.record')
            ->orderBy('id')
            ->get()
            ->filter(static fn (SimulationFact $fact): bool => mb_trim($fact->source_ref) !== '' && mb_trim($fact->evidence_quote) !== '')
            ->values()
            ->map(static function (SimulationFact $fact): SimulationFactData {
                $record = $fact->entry?->record;
                $value = $fact->details['value'];

                return new SimulationFactData(
                    $fact->id,
                    $fact->batch_id,
                    $record === null ? 'tank' : $record->area->value.':'.$record->legacy_id,
                    $fact->feature->value,
                    $fact->period,
                    $fact->feature->unit(),
                    is_array($value) ? ['min' => $value['min'], 'max' => $value['max']] : $value,
                    $fact->details['conditions'],
                    $fact->details['initial'],
                    $fact->source_ref,
                    $fact->evidence_quote,
                    $fact->revision,
                    $fact->details['labels'] ?? [],
                );
            })->all();
    }

    /** Liczba rekordów obszaru w aktywnej partii. */
    public function count(Area $area): int
    {
        return Entry::query()->inActiveBatch()->whereHas('record', fn ($q) => $q->where('area', $area->value))->count();
    }

    public function find(Area $area, string $id, ?int $batch = null): ?CatalogEntry
    {
        $entry = $this->records($area, [$id], $batch)
            ->with(['record', 'description', 'photos' => $this->visiblePhotosQuery($this->showTestPhotos())])
            ->first();

        return $entry === null ? null : $this->dto($entry, true);
    }

    /**
     * Lekka mapa nazw i wartości pól kategorii dla aktywnej (lub wskazanej) partii (cache per batch).
     * Klucz: `"{area}:{legacy_id}"`.
     *
     * @return array<string, array{name: string, values: array<string, list<string>>}>
     */
    public function categoryFieldMap(?int $batch = null): array
    {
        $batchId = $batch ?? $this->activeBatchId();
        if ($batchId === null) {
            return [];
        }

        /** @var array<string, array{name: string, values: array<string, list<string>>}> */
        return Cache::remember("kb.category_field_map.batch.{$batchId}", now()->addHour(), function () use ($batchId): array {
            $map = [];
            $entries = Entry::query()
                ->where('batch_id', $batchId)
                ->with('record:id,area,legacy_id')
                ->get(['id', 'record_id', 'name_pl', 'name_latin', 'product_name', 'fields', 'tokens']);

            foreach ($entries as $entry) {
                $record = $entry->record;
                $values = $entry->tokens;
                if ($values === []) {
                    foreach ($entry->fields as $header => $raw) {
                        if (trim($raw) === '') {
                            continue;
                        }
                        $parts = array_values(array_filter(array_map('trim', explode(';', $raw)), static fn (string $v): bool => $v !== ''));
                        if ($parts !== []) {
                            $values[$header] = $parts;
                        }
                    }
                }

                $map[$record->area->value.':'.$record->legacy_id] = [
                    'name' => $entry->label(),
                    'values' => $values,
                ];
            }

            return $map;
        });
    }

    /**
     * Nazwy rekordów obszaru obecnych w aktywnej partii (klucz: id). Brakujące id są pominięte.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function labels(Area $area, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->records($area, $ids)->with('record')
            ->get()->mapWithKeys(fn (Entry $e) => [$e->record->legacy_id => $e->label()])->all();
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> adresy bieżących zdjęć po ID rekordu
     */
    public function thumbnails(Area $area, array $ids, ?int $batch = null): array
    {
        return array_map(
            fn (array $thumb): string => $thumb['url'],
            $this->thumbnailPhotos($area, $ids, $batch),
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{url: string, is_test: bool, shop_name: string|null}> miniatury bieżących zdjęć z flagą testowego i nazwą sklepu po ID rekordu
     */
    public function thumbnailPhotos(Area $area, array $ids, ?int $batch = null): array
    {
        if ($ids === []) {
            return [];
        }

        $thumbnails = [];
        foreach ($this->records($area, $ids, $batch)->select(['id', 'record_id'])
            ->with(['record', 'photos' => $this->visiblePhotosQuery($this->showTestPhotos())])
            ->get() as $entry) {
            $photo = $entry->photos->first();
            $url = $photo?->publicUrl();
            if ($photo !== null && $url !== null) {
                $thumbnails[$entry->record->legacy_id] = [
                    'url' => $url,
                    'is_test' => ! $photo->verified && $photo->is_test,
                    'shop_name' => $photo->shop_name,
                ];
            }
        }

        return $thumbnails;
    }

    /**
     * Miniatury zdjęć dla ofert przypiętych do rekordów katalogu.
     * Najpierw szuka publicznie widocznego zdjęcia własnego sklepu (`shop_id === $shopId`),
     * w przeciwnym razie wybiera pierwsze publicznie widoczne zdjęcie rekordu z bazy wiedzy (`is_fallback = true`).
     * Klucz wynikowy: `"{area}:{legacy_id}:{shop_id}"`.
     *
     * @param  list<array{area: Area, legacy_id: string, shop_id: int}>  $offers
     * @return array<string, array{url: string, is_fallback: bool, is_test: bool, shop_name: string|null}>
     */
    public function offerThumbnails(array $offers, ?int $batch = null): array
    {
        if ($offers === []) {
            return [];
        }

        /** @var array<string, list<string>> $idsByArea */
        $idsByArea = [];
        foreach ($offers as $offer) {
            $idsByArea[$offer['area']->value][] = $offer['legacy_id'];
        }

        $showTest = $this->showTestPhotos();
        /** @var array<string, EloquentCollection<int, Photo>> $photosByRecord */
        $photosByRecord = [];
        foreach ($idsByArea as $areaValue => $ids) {
            $area = Area::from($areaValue);
            $entries = $this->records($area, array_values(array_unique($ids)), $batch)
                ->select(['id', 'record_id'])
                ->with(['record', 'photos' => $this->visiblePhotosQuery($showTest)])
                ->get();

            foreach ($entries as $entry) {
                $photosByRecord[$areaValue.':'.$entry->record->legacy_id] = $entry->photos;
            }
        }

        $result = [];
        foreach ($offers as $offer) {
            $recordKey = $offer['area']->value.':'.$offer['legacy_id'];
            $resultKey = $recordKey.':'.$offer['shop_id'];
            if (isset($result[$resultKey])) {
                continue;
            }

            $photos = $photosByRecord[$recordKey] ?? null;
            if ($photos === null || $photos->isEmpty()) {
                continue;
            }

            $ownPhoto = $photos->first(
                static fn (Photo $photo): bool => $photo->shop_id === $offer['shop_id'] && $photo->publicUrl() !== null,
            );

            if ($ownPhoto !== null) {
                $ownUrl = $ownPhoto->publicUrl();
                if ($ownUrl !== null) {
                    $result[$resultKey] = [
                        'url' => $ownUrl,
                        'is_fallback' => false,
                        'is_test' => ! $ownPhoto->verified && $ownPhoto->is_test,
                        'shop_name' => $ownPhoto->shop_name,
                    ];

                    continue;
                }
            }

            $fallbackPhoto = $photos->first(
                static fn (Photo $photo): bool => $photo->publicUrl() !== null,
            );
            $fallbackUrl = $fallbackPhoto?->publicUrl();
            if ($fallbackPhoto !== null && $fallbackUrl !== null) {
                $result[$resultKey] = [
                    'url' => $fallbackUrl,
                    'is_fallback' => true,
                    'is_test' => ! $fallbackPhoto->verified && $fallbackPhoto->is_test,
                    'shop_name' => $fallbackPhoto->shop_name,
                ];
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $ids
     * @return Builder<Entry>
     */
    private function records(Area $area, array $ids, ?int $batch = null): Builder
    {
        return Entry::query()->inBatch($batch)
            ->whereHas('record', fn ($q) => $q->where('area', $area->value)->whereIn('legacy_id', $ids));
    }

    /**
     * Wyszukiwanie po nazwie (polskiej, łacińskiej, produktu) lub pełnym ID rekordu, bez rozróżniania wielkości liter
     * i polskich znaków.
     *
     * @param  list<Area>|null  $areas
     * @return list<CatalogEntry>
     */
    public function search(string $phrase, ?array $areas = null, ?int $batch = null, bool $applyLimit = true, ?int $limit = null): array
    {
        $needle = self::fold($phrase);
        if (mb_strlen($needle) < (int) $this->settings->get(SettingKey::SearchMinChars)) {
            return [];
        }

        return Entry::query()->inBatch($batch)->with('record')
            ->where(fn ($q) => $q->where('search_text', 'like', '%'.addcslashes($needle, '%_\\').'%')
                ->orWhereHas('record', fn ($r) => $r->whereRaw('lower(legacy_id) = ?', [trim($needle)])))
            ->when($areas !== null, fn ($q) => $q->whereHas('record', fn ($r) => $r->whereIn('area', array_map(fn (Area $a) => $a->value, $areas ?? []))))
            ->orderBy('id')
            ->when($applyLimit, fn ($q) => $q->limit($limit ?? (int) $this->settings->get(SettingKey::SearchMaxHits)))
            ->get()
            ->map(fn (Entry $e) => $this->dto($e))->all();
    }

    /** Klucz wyszukiwania: małe litery bez znaków diakrytycznych (ł → l). */
    public static function fold(string $text): string
    {
        return Str::lower(Str::ascii($text));
    }

    private function showTestPhotos(): bool
    {
        return (bool) $this->settings->get(SettingKey::ShowTestPhotos);
    }

    private function visiblePhotosQuery(bool $showTest): Closure
    {
        return fn ($q) => $q
            ->publiclyVisible($showTest)
            ->where(fn ($p) => $p
                ->where(fn ($u) => $u->whereNotNull('url')->where('url', '!=', ''))
                ->orWhere(fn ($f) => $f->whereNotNull('file_path')->where('file_path', '!=', '')))
            ->orderedByPriority();
    }

    private function dto(Entry $entry, bool $full = false, bool $withDescription = false): CatalogEntry
    {
        return new CatalogEntry(
            $entry->record->area, $entry->record->legacy_id, $entry->label(), $entry->name_latin ?: null,
            $entry->fields, $entry->tokens,
            $full || $withDescription ? $entry->description?->body : null,
            $full ? $entry->photos->map(fn (Photo $p) => [
                'id' => $p->id,
                'url' => $p->publicUrl(),
                'author' => $p->author,
                'licence' => $p->licence,
                'is_test' => ! $p->verified && $p->is_test,
                'is_shop' => $p->isFromShop(),
                'shop_id' => $p->shop_id,
                'shop_name' => $p->shop_name,
            ])->all() : [],
        );
    }
}
