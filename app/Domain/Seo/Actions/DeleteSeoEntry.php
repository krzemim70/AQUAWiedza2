<?php

namespace App\Domain\Seo\Actions;

use App\Domain\Seo\Contracts\PublicSeo;
use App\Domain\Seo\Models\SeoEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/** Usuwa nadpisanie SEO (strona wraca do domyślnych metadanych) i zapisuje ślad w audycie. */
class DeleteSeoEntry
{
    public function __construct(private PublicSeo $publicSeo) {}

    public function handle(User $actor, SeoEntry $entry, string $reason): void
    {
        Gate::forUser($actor)->authorize('manage-settings');

        $cleanReason = SaveSeoEntry::cleanText($reason);
        Validator::make(
            ['reason' => $cleanReason],
            ['reason' => ['required', 'string', 'max:255']],
            [],
            ['reason' => 'powód usunięcia'],
        )->validate();

        DB::transaction(function () use ($actor, $entry, $cleanReason): void {
            $locked = SeoEntry::query()->lockForUpdate()->findOrFail($entry->id);

            $old = [
                'path' => $locked->path,
                'title' => $locked->title,
                'description' => $locked->description,
                'version' => $locked->version,
            ];

            activity('seo_entries')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('deleted')
                ->withProperties([
                    'old' => $old,
                    'new' => null,
                    'reason' => $cleanReason,
                ])
                ->log('Usunięto nadpisanie metadanych SEO (przywrócono domyślne).');

            $locked->delete();

            DB::afterCommit(fn () => $this->publicSeo->forgetEntries());
        });
    }
}
