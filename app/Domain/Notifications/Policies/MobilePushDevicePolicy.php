<?php

namespace App\Domain\Notifications\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia zarządzania zarejestrowanymi urządzeniami push użytkownika. */
class MobilePushDevicePolicy
{
    public function __construct(private ResolveAccess $access) {}

    public function viewAny(User $actor): Response
    {
        $decision = $this->access->handle($actor, Feature::PushNotifications);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do powiadomień push.');
    }

    public function create(User $actor): Response
    {
        return $this->viewAny($actor);
    }

    public function delete(User $actor, MobilePushDevice $device): Response
    {
        if ($device->user_id !== $actor->id) {
            return Response::deny('Brak dostępu do tego urządzenia.');
        }

        return $this->viewAny($actor);
    }
}
