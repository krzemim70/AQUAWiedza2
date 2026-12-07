<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Domain\Shops\Services\ServiceRequests;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Firma oznacza przyjęte zgłoszenie usługi jako zrealizowane.
 */
class CompleteServiceRequest
{
    public function __construct(private ServiceRequests $requests) {}

    public function handle(User $actor, ServiceRequest $request, ?string $note = null): ServiceRequest
    {
        $cleanNote = $note !== null ? trim(str_replace(["\r\n", "\r"], "\n", $note)) : null;
        if ($cleanNote === '') {
            $cleanNote = null;
        }

        if ($cleanNote !== null) {
            Validator::make(
                ['note' => $cleanNote],
                ['note' => ['string', 'max:500']],
                ['note.max' => 'Notatka może mieć najwyżej 500 znaków.'],
            )->validate();
        }

        return DB::transaction(function () use ($actor, $request, $cleanNote): ServiceRequest {
            $locked = $this->requests->lock($request);
            $locked->loadMissing('shop');
            Gate::forUser($actor)->authorize('complete', $locked);

            $this->requests->move(
                $locked,
                ServiceRequestState::Completed,
                $actor,
                $cleanNote ?? 'Oznaczono usługę jako zrealizowaną',
            );
            $this->requests->notify($locked, 'completed');

            activity('service_requests')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('service_request_completed')
                ->withProperties([
                    'shop_id' => $locked->shop_id,
                    'public_id' => $locked->public_id,
                    'state' => $locked->state->value,
                    'version' => $locked->version,
                ])
                ->log('Oznaczono zgłoszenie usługi jako zrealizowane.');

            return $locked->refresh();
        });
    }
}
