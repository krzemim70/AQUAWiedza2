<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\JournalEntry;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

/** Paginowana lista wpisów dziennika zbiornika od najnowszych; po końcu Pro nadal dostępna tylko do odczytu. */
class ListJournalEntries
{
    public function __construct(private Access $access) {}

    /** @return LengthAwarePaginator<int, JournalEntry> */
    public function handle(User $actor, int $tankId, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $tank = $this->access->tank($actor, $tankId, Feature::TankView);
        Gate::forUser($actor)->authorize('viewAny', [JournalEntry::class, $tank]);

        $safePerPage = max(1, min(100, $perPage));
        $safePage = max(1, $page);

        return $tank->journalEntries()
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->paginate($safePerPage, ['*'], 'page', $safePage);
    }
}
