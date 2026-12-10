<?php

namespace App\Domain\Advisor\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Uprawnienia i dzienny limit pytań Asystenta rozstrzygane przez ResolveAccess. */
class AssistantPolicy
{
    public function __construct(private ResolveAccess $access) {}

    public function query(User $actor, int $usedToday = 0): Response
    {
        $decision = $this->access->handle($actor, Feature::AssistantQuery, [
            'assistant_daily_count' => $usedToday,
        ]);

        return $decision->allowed
            ? Response::allow()
            : Response::deny($decision->message ?? 'Wykorzystano dzienny limit pytań Asystenta.');
    }
}
