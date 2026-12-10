<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Models\Measurement;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/** Historia pomiarów od najnowszego; dla planu Free (Tank) ograniczona liczbą dni z ustawień. */
class ListMeasurements
{
    public function __construct(private Access $access) {}

    /** @return Collection<int, Measurement> */
    public function handle(User $actor, int $tankId, int $limit = 200): Collection
    {
        $tank = $this->access->tank($actor, $tankId, Feature::MeasurementHistory);
        $days = $this->access->measurementHistoryDays($actor);

        return $tank->measurements()
            ->when($days !== null, fn ($query) => $query->where('measured_at', '>=', now()->utc()->subDays($days)))
            ->orderByDesc('measured_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function hasOlderMeasurements(User $actor, int $tankId): bool
    {
        $tank = $this->access->tank($actor, $tankId, Feature::MeasurementHistory);
        $days = $this->access->measurementHistoryDays($actor);
        if ($days === null) {
            return false;
        }

        return $tank->measurements()
            ->where('measured_at', '<', now()->utc()->subDays($days))
            ->exists();
    }
}
