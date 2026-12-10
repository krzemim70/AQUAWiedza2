<?php

namespace App\Domain\Notifications\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class NotificationPreferencePolicy
{
    public function __construct(private ResolveAccess $access) {}

    public function update(User $actor, User $target): Response
    {
        if ($actor->id !== $target->id) {
            return Response::deny('Możesz zmieniać wyłącznie własne ustawienia powiadomień.');
        }

        $decision = $this->access->handle($actor, Feature::OwnData);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Brak dostępu do zmiany ustawień powiadomień.');
    }
}
