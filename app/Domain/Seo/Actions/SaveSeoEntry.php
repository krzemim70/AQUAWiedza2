<?php

namespace App\Domain\Seo\Actions;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\Seo\Contracts\PublicSeo;
use App\Domain\Seo\Data\SaveSeoEntryData;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Seo\Models\SeoEntryVersion;
use App\Domain\Seo\SeoPageRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Tworzy lub aktualizuje nadpisanie metadanych SEO wraz z wersjonowaniem i audytem. */
class SaveSeoEntry
{
    public function __construct(
        private Catalog $catalog,
        private PublicSeo $publicSeo,
    ) {}

    public function handle(SaveSeoEntryData $data): SeoEntry
    {
        Gate::forUser($data->actor)->authorize('manage-settings');

        $title = self::cleanText($data->title);
        $description = self::cleanText($data->description);
        $reason = self::cleanText($data->reason);

        Validator::make(
            [
                'kind' => $data->kind,
                'title' => $title,
                'description' => $description,
                'reason' => $reason,
            ],
            [
                'kind' => ['required', 'in:'.SeoEntry::KIND_PAGE.','.SeoEntry::KIND_CATALOG],
                'title' => ['required', 'string', 'max:160'],
                'description' => ['required', 'string', 'max:320'],
                'reason' => ['required', 'string', 'max:255'],
            ],
            [],
            [
                'kind' => 'typ wpisu',
                'title' => 'tytuł',
                'description' => 'opis',
                'reason' => 'powód zmiany',
            ],
        )->validate();

        if ($data->kind === SeoEntry::KIND_PAGE) {
            $path = PublicSeo::normalizePath((string) $data->path);
            if (! SeoPageRegistry::has($path)) {
                throw ValidationException::withMessages(['path' => 'Wybierz poprawną stronę publiczną z rejestru.']);
            }
            $area = null;
            $legacyId = null;
        } else {
            $area = $data->area;
            $legacyId = trim((string) $data->legacyId);
            if ($area === null || $legacyId === '' || $this->catalog->find($area, $legacyId) === null) {
                throw ValidationException::withMessages(['catalog_key' => 'Wybrany rekord nie istnieje w aktywnym katalogu.']);
            }
            $path = '/katalog/'.$area->value.'/'.$legacyId;
        }

        return DB::transaction(function () use ($data, $path, $area, $legacyId, $title, $description, $reason): SeoEntry {
            $entry = SeoEntry::query()->where('path', $path)->lockForUpdate()->first();
            $isNew = $entry === null;

            if ($entry === null) {
                $entry = SeoEntry::query()->create([
                    'path' => $path,
                    'kind' => $data->kind,
                    'area' => $area,
                    'legacy_id' => $legacyId,
                    'title' => $title,
                    'description' => $description,
                    'version' => 1,
                    'updated_by' => $data->actor->id,
                ]);
                $old = null;
            } else {
                if ($entry->title === $title && $entry->description === $description) {
                    return $entry;
                }

                $old = [
                    'path' => $entry->path,
                    'title' => $entry->title,
                    'description' => $entry->description,
                    'version' => $entry->version,
                ];

                $entry->fill([
                    'title' => $title,
                    'description' => $description,
                    'version' => $entry->version + 1,
                    'updated_by' => $data->actor->id,
                ]);
                $entry->save();
            }

            SeoEntryVersion::query()->create([
                'seo_entry_id' => $entry->id,
                'version' => $entry->version,
                'title' => $entry->title,
                'description' => $entry->description,
                'reason' => $reason,
                'created_by' => $data->actor->id,
                'created_at' => now(),
            ]);

            activity('seo_entries')
                ->performedOn($entry)
                ->causedBy($data->actor)
                ->event($isNew ? 'created' : 'updated')
                ->withProperties([
                    'old' => $old,
                    'new' => [
                        'path' => $entry->path,
                        'title' => $entry->title,
                        'description' => $entry->description,
                        'version' => $entry->version,
                    ],
                    'reason' => $reason,
                ])
                ->log($isNew ? 'Utworzono nadpisanie metadanych SEO.' : 'Zaktualizowano metadane SEO.');

            DB::afterCommit(fn () => $this->publicSeo->forgetEntries());

            return $entry->refresh();
        });
    }

    public static function cleanText(string $value): string
    {
        return Str::squish(strip_tags($value));
    }
}
