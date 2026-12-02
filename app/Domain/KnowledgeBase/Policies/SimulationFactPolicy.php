<?php

namespace App\Domain\KnowledgeBase\Policies;

use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

class SimulationFactPolicy
{
    public function __construct(private Settings $settings) {}

    public function viewAny(User $user): bool
    {
        return $this->create($user);
    }

    public function create(User $user): bool
    {
        return $this->settings->get(SettingKey::CreatorSimulation) === true
            && Gate::forUser($user)->allows('create', RecordSpec::class);
    }

    public function update(User $user): bool
    {
        return $this->create($user);
    }

    public function verify(User $user): bool
    {
        return $this->create($user);
    }

    public function withdraw(User $user): bool
    {
        return $this->create($user);
    }
}
