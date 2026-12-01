<?php

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Publikuje kampanię ze stanu szkicu, udostępniając ją sklepom i stronom /promocje w jej oknie czasowym. */
class PublishCampaign
{
    public function handle(User $actor, Campaign $campaign): Campaign
    {
        Gate::forUser($actor)->authorize('manage-users');

        return DB::transaction(function () use ($actor, $campaign): Campaign {
            $campaign = Campaign::lockForUpdate()->findOrFail($campaign->id);

            if ($campaign->state !== CampaignState::Draft) {
                throw ValidationException::withMessages(['state' => 'Opublikować można wyłącznie kampanię w stanie szkicu.']);
            }
            if ($campaign->ends_at->lte(now())) {
                throw ValidationException::withMessages(['ends_at' => 'Nie można opublikować kampanii, której data zakończenia już minęła.']);
            }

            $campaign->forceFill(['state' => CampaignState::Published])->save();

            activity('campaigns')
                ->performedOn($campaign)
                ->causedBy($actor)
                ->event('published')
                ->withProperties([
                    'slug' => $campaign->slug,
                    'name' => $campaign->name,
                ])
                ->log('Opublikowano kampanię promocyjną.');

            return $campaign->refresh();
        });
    }
}
