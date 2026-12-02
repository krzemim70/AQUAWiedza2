<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SimulationFact;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReviewSimulationFact
{
    public function handle(User $actor, SimulationFact $fact, bool $approve, string $revision): SimulationFact
    {
        $ability = $approve ? 'verify' : 'withdraw';
        Gate::forUser($actor)->authorize($ability, $fact);

        return DB::transaction(function () use ($actor, $fact, $approve, $revision, $ability): SimulationFact {
            $fact = SimulationFact::query()->lockForUpdate()->findOrFail($fact->id);
            if ($fact->revision !== $revision) {
                throw ValidationException::withMessages(['revision' => 'Treść lub akceptacja uległa zmianie. Otwórz formularz ponownie.']);
            }

            $verified = $fact->status === RecordSpecStatus::Verified;
            if ($verified === $approve) {
                return $fact;
            }

            $fact->fill([
                'status' => $approve ? RecordSpecStatus::Verified : RecordSpecStatus::Disabled,
                'verified_by' => $approve ? $actor->id : null,
                'verified_at' => $approve ? now() : null,
                'revision' => (string) Str::uuid(),
            ])->save();

            activity('catalog_simulation_facts')->performedOn($fact)->causedBy($actor)->event($ability)
                ->withProperties(['revision' => $fact->revision, 'previous_revision' => $revision])
                ->log($approve ? 'Specjalista zatwierdził fakt symulacji.' : 'Wycofano akceptację faktu symulacji.');

            return $fact;
        });
    }
}
