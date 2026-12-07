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
 * Anulowanie otwartego zgłoszenia usługi przez klienta, firmę lub administratora.
 */
class CancelServiceRequest
{
    public function __construct(private ServiceRequests $requests) {}

    public function handle(User $actor, ServiceRequest $request, ?string $reason = null): ServiceRequest
    {
        $cleanReason = $reason !== null ? trim(str_replace(["\r\n", "\r"], "\n", $reason)) : null;
        if ($cleanReason === '') {
            $cleanReason = null;
        }

        return DB::transaction(function () use ($actor, $request, $cleanReason): ServiceRequest {
            $locked = $this->requests->lock($request);
            $locked->loadMissing('shop');
            Gate::forUser($actor)->authorize('cancel', $locked);

            $isCustomer = $locked->user_id !== null && $locked->user_id === $actor->id;

            Validator::make(
                ['reason' => $cleanReason],
                ['reason' => $isCustomer ? ['nullable', 'string', 'max:500'] : ['required', 'string', 'min:3', 'max:500']],
                [
                    'reason.required' => 'Podaj powód anulowania zgłoszenia.',
                    'reason.min' => 'Powód anulowania musi mieć co najmniej 3 znaki.',
                    'reason.max' => 'Powód anulowania może mieć najwyżej 500 znaków.',
                ],
                ['reason' => 'powód anulowania'],
            )->validate();

            $finalReason = $cleanReason ?? 'Anulowane przez klienta';
            $locked->cancellation_reason = $finalReason;

            $this->requests->move($locked, ServiceRequestState::Cancelled, $actor, $finalReason);
            $this->requests->notify($locked, $isCustomer ? 'cancelled_by_customer' : 'cancelled_by_shop');

            activity('service_requests')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('service_request_cancelled')
                ->withProperties([
                    'shop_id' => $locked->shop_id,
                    'public_id' => $locked->public_id,
                    'state' => $locked->state->value,
                    'by_customer' => $isCustomer,
                    'version' => $locked->version,
                ])
                ->log('Anulowano zgłoszenie usługi.');

            return $locked->refresh();
        });
    }
}
