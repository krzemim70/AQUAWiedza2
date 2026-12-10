<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeleteTank
{
    public function __construct(private Access $access) {}

    /** Obsada, pomiary, dziennik i przypomnienia (z wystąpieniami) znikają kaskadą kluczy obcych w tej samej transakcji. */
    public function handle(User $actor, int $tankId): void
    {
        DB::transaction(function () use ($actor, $tankId): void {
            $tank = $this->access->tank($actor, $tankId);
            Gate::forUser($actor)->authorize('delete', $tank);
            $tank->delete();
        });
    }
}
