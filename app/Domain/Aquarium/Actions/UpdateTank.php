<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Models\Tank;
use App\Models\User;

/** Edycja zbiornika; zbiorniki ponad limit planu Free po zakończeniu Pro są tylko do odczytu. */
class UpdateTank
{
    public function __construct(private Access $access) {}

    public function handle(User $actor, int $tankId, TankData $data): Tank
    {
        $tank = $this->access->editableTank($actor, $tankId);
        $tank->update($data->attributes());

        return $tank;
    }
}
