<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\CalculatorLimits;
use App\Domain\Aquarium\Data\PlanData;
use App\Domain\Aquarium\Data\SceneLayout;
use App\Domain\Aquarium\Exceptions\CreatorPlanConflict;
use App\Domain\Aquarium\Models\TankPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Edycja parametrów własnego szkicu planu (bez ponownego sprawdzania limitu planów). */
class UpdatePlan
{
    public function __construct(
        private Access $access,
        private CalculatorLimits $limits,
    ) {}

    public function handle(
        User $actor,
        int $planId,
        PlanData $data,
        ?string $expectedRevision = null,
    ): TankPlan {
        $attributes = $data->attributes();

        return DB::transaction(function () use ($actor, $planId, $attributes, $expectedRevision): TankPlan {
            $plan = $this->access->plan($actor, $planId, forUpdate: true);
            $plan->load('items');

            if ($plan->state !== TankPlan::DRAFT) {
                throw ValidationException::withMessages(['plan' => 'Ten plan został już zamieniony w zbiornik.']);
            }

            if (SceneLayout::unsupported($plan->scene_layout)) {
                throw ValidationException::withMessages(['plan' => 'Plan ma układ w nieobsługiwanej wersji. Zapis tego planu jest zablokowany.']);
            }

            if ($expectedRevision !== null && $plan->creatorRevision() !== $expectedRevision) {
                throw new CreatorPlanConflict;
            }

            if ($plan->scene_layout !== null) {
                $quantities = [];
                foreach ($plan->items as $item) {
                    $quantities[$item->area->value.':'.$item->catalog_id] = (int) $item->quantity;
                }

                try {
                    SceneLayout::validate($plan->scene_layout, $attributes['liters'], $quantities, $this->limits);
                } catch (ValidationException) {
                    throw ValidationException::withMessages([
                        'scene_layout' => 'Zmiana składu lub litrażu wymaga edycji zapisanego układu sceny.',
                    ]);
                }
            }

            $plan->update($attributes);

            return $plan->refresh();
        }, attempts: 3);
    }
}
