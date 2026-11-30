<?php

namespace App\Domain\Seo\Actions;

use App\Domain\Seo\Contracts\PublicSeo;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Seo\Models\SeoEntryVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Przywraca historyczną wersję metadanych SEO jako nową kolejną wersję (historia pozostaje niezmienna). */
class RestoreSeoEntryVersion
{
    public function __construct(private PublicSeo $publicSeo) {}

    public function handle(User $actor, SeoEntry $entry, int $versionNumber, string $reason): SeoEntry
    {
        Gate::forUser($actor)->authorize('manage-settings');

        $cleanReason = SaveSeoEntry::cleanText($reason);
        Validator::make(
            ['reason' => $cleanReason],
            ['reason' => ['required', 'string', 'max:255']],
            [],
            ['reason' => 'powód przywrócenia'],
        )->validate();

        return DB::transaction(function () use ($actor, $entry, $versionNumber, $cleanReason): SeoEntry {
            $locked = SeoEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $target = SeoEntryVersion::query()
                ->where('seo_entry_id', $locked->id)
                ->where('version', $versionNumber)
                ->first();

            if ($target === null) {
                throw ValidationException::withMessages(['version' => 'Wybrana wersja metadanych nie istnieje.']);
            }

            $old = [
                'path' => $locked->path,
                'title' => $locked->title,
                'description' => $locked->description,
                'version' => $locked->version,
            ];

            $locked->fill([
                'title' => $target->title,
                'description' => $target->description,
                'version' => $locked->version + 1,
                'updated_by' => $actor->id,
            ]);
            $locked->save();

            SeoEntryVersion::query()->create([
                'seo_entry_id' => $locked->id,
                'version' => $locked->version,
                'title' => $locked->title,
                'description' => $locked->description,
                'reason' => $cleanReason,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            activity('seo_entries')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('restored')
                ->withProperties([
                    'old' => $old,
                    'new' => [
                        'path' => $locked->path,
                        'title' => $locked->title,
                        'description' => $locked->description,
                        'version' => $locked->version,
                    ],
                    'restored_from_version' => $versionNumber,
                    'reason' => $cleanReason,
                ])
                ->log('Przywrócono historyczną wersję metadanych SEO.');

            DB::afterCommit(fn () => $this->publicSeo->forgetEntries());

            return $locked->refresh();
        });
    }
}
