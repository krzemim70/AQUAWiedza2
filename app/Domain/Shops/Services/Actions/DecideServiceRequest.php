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
 * Firma przyjmuje albo odrzuca nowe zgłoszenie usługi (odrzucenie wymaga powodu).
 */
class DecideServiceRequest
{
    public function __construct(private ServiceRequests $requests) {}

    public function handle(User $actor, ServiceRequest $request, bool $accept, ?string $rejectionReason = null): ServiceRequest
    {
        $reason = $rejectionReason !== null ? trim(str_replace(["\r\n", "\r"], "\n", $rejectionReason)) : null;
        if ($reason === '') {
            $reason = null;
        }

        if (! $accept) {
            Validator::make(
                ['rejection_reason' => $reason],
                ['rejection_reason' => ['required', 'string', 'min:3', 'max:500']],
                [
                    'rejection_reason.required' => 'Podaj powód odrzucenia zgłoszenia.',
                    'rejection_reason.min' => 'Powód odrzucenia musi mieć co najmniej 3 znaki.',
                    'rejection_reason.max' => 'Powód odrzucenia może mieć najwyżej 500 znaków.',
                ],
                ['rejection_reason' => 'powód odrzucenia'],
            )->validate();
        }

        return DB::transaction(function () use ($actor, $request, $accept, $reason): ServiceRequest {
            $locked = $this->requests->lock($request);
            $locked->loadMissing('shop');
            Gate::forUser($actor)->authorize('decide', $locked);

            $locked->decided_at = now();
            if (! $accept) {
                $locked->rejection_reason = $reason;
            }

            $targetState = $accept ? ServiceRequestState::Accepted : ServiceRequestState::Rejected;
            $this->requests->move($locked, $targetState, $actor, $accept ? 'Przyjęto zgłoszenie' : $reason);
            $this->requests->notify($locked, $accept ? 'accepted' : 'rejected');

            activity('service_requests')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event($accept ? 'service_request_accepted' : 'service_request_rejected')
                ->withProperties([
                    'shop_id' => $locked->shop_id,
                    'public_id' => $locked->public_id,
                    'state' => $locked->state->value,
                    'version' => $locked->version,
                ])
                ->log($accept ? 'Przyjęto zgłoszenie usługi.' : 'Odrzucono zgłoszenie usługi.');

            return $locked->refresh();
        });
    }
}
