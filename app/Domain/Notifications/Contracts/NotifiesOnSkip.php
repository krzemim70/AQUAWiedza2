<?php

namespace App\Domain\Notifications\Contracts;

use App\Models\User;

/** Powiadomienie, które chce cofnąć własne oznaczenie epizodu, gdy kolejka pominie wysyłkę we wszystkich kanałach. */
interface NotifiesOnSkip
{
    public function handleGateSkipped(User $notifiable): void;
}
