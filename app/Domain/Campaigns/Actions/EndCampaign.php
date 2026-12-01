<?php

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Kończy opublikowaną kampanię przed czasem. Nie zmienia cen promocyjnych ofert sklepów —
 * działają dalej jako zwykłe promocje sklepu bez plakietki kampanii i znikają z /promocje/{slug}.
 */
class EndCampaign
{
    public function handle(User $actor, Campaign $campaign, string $reason): Campaign
    {
        Gate::forUser($actor)->authorize('manage-users');

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Podaj powód zakończenia kampanii.']);
        }
        if (mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Powód zakończenia może mieć maksymalnie 255 znaków.']);
        }

        return DB::transaction(function () use ($actor, $campaign, $reason): Campaign {
            $campaign = Campaign::lockForUpdate()->findOrFail($campaign->id);

            if ($campaign->state !== CampaignState::Published) {
                throw ValidationException::withMessages(['state' => 'Zakończyć przed czasem można wyłącznie opublikowaną kampanię.']);
            }

            $campaign->forceFill(['state' => CampaignState::Ended])->save();

            activity('campaigns')
                ->performedOn($campaign)
                ->causedBy($actor)
                ->event('ended')
                ->withProperties([
                    'slug' => $campaign->slug,
                    'name' => $campaign->name,
                    'reason' => $reason,
                ])
                ->log('Zakończono kampanię promocyjną.');

            return $campaign->refresh();
        });
    }
}
