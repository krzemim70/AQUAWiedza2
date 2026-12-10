<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DeletePlan
{
    public function __construct(private Access $access) {}

    /** Pozycje znikają kaskadą; zbiornik utworzony z planu zostaje. */
    public function handle(User $actor, int $planId): void
    {
        DB::transaction(function () use ($actor, $planId): void {
            $plan = $this->access->plan($actor, $planId);
            Gate::forUser($actor)->authorize('delete', $plan);
            $plan->delete();
        });
    }
}
