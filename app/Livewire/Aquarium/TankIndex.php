<?php

namespace App\Livewire\Aquarium;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Actions\UpcomingReminders;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Domain\IdentityAccess\Models\Feature;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Layout('layouts.aquarist')]
#[Title('Moje akwarium | Aikwarium')]
class TankIndex extends Component
{
    public function render(): View
    {
        $user = auth()->user();
        $access = app(Access::class);
        $tanks = Tank::ownedBy($user)->orderBy('id')->get();
        $add = ['tank_count' => $tanks->count()];
        $readOnlyTankIds = $tanks
            ->filter(static fn (Tank $tank): bool => ! Gate::forUser($user)->allows('update', $tank))
            ->pluck('id')
            ->all();

        return view('livewire.aquarium.tank-index', [
            'tanks' => $tanks,
            'prefill' => request()->query->all(),
            'canPlan' => $access->allows($user, Feature::TankPlan),
            'canQuickMeasure' => $access->allows($user, Feature::QuickMeasurement),
            'canAdd' => $access->allows($user, Feature::TankAdd, $add),
            'addMessage' => $access->message($user, Feature::TankAdd, $add),
            'upcoming' => $access->allows($user, Feature::Reminders) ? app(UpcomingReminders::class)->handle($user) : null,
            'proTrial' => app(GetProTrialStatus::class)->handle($user),
            'tier' => $user->tier(),
            'readOnlyTankIds' => $readOnlyTankIds,
            'tankReadOnlyMessage' => $access->tankReadOnlyMessage($user),
        ]);
    }
}
