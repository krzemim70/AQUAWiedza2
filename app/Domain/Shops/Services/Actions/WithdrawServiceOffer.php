<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Wycofuje opublikowaną lub oczekującą na moderację ofertę usługi. */
class WithdrawServiceOffer
{
    public function handle(User $actor, ServiceOffer $offer): ServiceOffer
    {
        Gate::forUser($actor)->authorize('withdraw', $offer);

        return DB::transaction(function () use ($actor, $offer): ServiceOffer {
            $offer = ServiceOffer::query()->lockForUpdate()->findOrFail($offer->id);

            if (! in_array($offer->state, [ServiceOfferState::Published, ServiceOfferState::PendingModeration], true)) {
                throw ValidationException::withMessages([
                    'service_offer' => 'Wycofać można tylko opublikowaną lub oczekującą na moderację ofertę usługi.',
                ]);
            }

            $offer->forceFill([
                'state' => ServiceOfferState::Withdrawn,
                'version' => $offer->version + 1,
            ])->save();

            activity('service_offers')
                ->performedOn($offer)
                ->causedBy($actor)
                ->event('service_offer_withdrawn')
                ->withProperties([
                    'shop_id' => $offer->shop_id,
                    'version' => $offer->version,
                ])
                ->log('Wycofano ofertę usługi.');

            return $offer->refresh();
        });
    }
}
