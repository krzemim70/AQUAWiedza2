<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Usuwa własny wpis dziennika zbiornika (działa także w trybie tylko do odczytu po zakończeniu Pro). */
class DeleteJournalEntry
{
    public function __construct(private Access $access) {}

    public function handle(User $actor, int $tankId, int $entryId): void
    {
        $entry = $this->access->journalEntry($actor, $tankId, $entryId);
        Gate::forUser($actor)->authorize('delete', $entry);

        DB::transaction(static function () use ($entry): void {
            $entry->delete();
        });
    }
}
