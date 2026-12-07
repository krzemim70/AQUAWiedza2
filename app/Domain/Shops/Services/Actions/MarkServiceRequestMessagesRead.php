<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessage;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Policies\ServiceRequestPolicy;
use App\Models\User;

/** Oznacza nieprzeczytane wiadomości drugiej strony w wątku zgłoszenia usługi jako przeczytane. */
class MarkServiceRequestMessagesRead
{
    public function __construct(private ServiceRequestPolicy $policy) {}

    public function handle(
        User $actor,
        ServiceRequest $request,
        ?ServiceRequestMessageAuthor $asRole = null,
    ): int {
        $request->loadMissing('shop');
        $this->policy->markMessagesRead($actor, $request, $asRole)->authorize();

        if (! $request->contactVisible()) {
            return 0;
        }

        $readerRole = $this->policy->resolveMessageRole($actor, $request, $asRole);
        if ($readerRole === null) {
            return 0;
        }

        $otherRole = $readerRole === ServiceRequestMessageAuthor::Customer
            ? ServiceRequestMessageAuthor::Shop
            : ServiceRequestMessageAuthor::Customer;

        return ServiceRequestMessage::query()
            ->where('request_id', $request->id)
            ->where('author_role', $otherRole->value)
            ->whereNull('read_at')
            ->whereNull('pseudonymized_at')
            ->update(['read_at' => now()]);
    }
}
