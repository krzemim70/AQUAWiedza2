<?php

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Data\CampaignData;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy szkic kampanii promocyjnej albo aktualizuje istniejącą kampanię.
 * Dla opublikowanej kampanii blokuje zmianę adresu (slug), zawężenie okna czasowego i podniesienie minimalnej obniżki.
 * Zakończonej kampanii nie można edytować.
 */
class SaveCampaign
{
    public function handle(User $actor, CampaignData $data, ?Campaign $campaign = null): Campaign
    {
        Gate::forUser($actor)->authorize('manage-users');

        $slug = Str::lower(trim($data->slug));
        $name = trim($data->name);
        $description = $data->description !== null && trim($data->description) !== '' ? trim($data->description) : null;
        $badgeText = trim($data->badgeText);
        $tz = (string) config('app.timezone');
        $startsAt = Carbon::instance($data->startsAt)->setTimezone($tz);
        $endsAt = Carbon::instance($data->endsAt)->setTimezone($tz);
        $minDiscount = $data->minDiscountPercent;

        Validator::make([
            'name' => $name,
            'slug' => $slug,
            'description' => $description,
            'badge_text' => $badgeText,
            'starts_at' => $startsAt->toDateTimeString(),
            'ends_at' => $endsAt->toDateTimeString(),
            'min_discount_percent' => $minDiscount,
        ], [
            'name' => ['required', 'string', 'max:120'],
            'slug' => [
                'required',
                'string',
                'max:120',
                'regex:/^[a-z0-9-]+$/',
                Rule::unique('campaigns', 'slug')->ignore($campaign?->id),
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'badge_text' => [
                'required',
                'string',
                'max:40',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }
                    if (str_contains($value, '%') || preg_match('/\b(procent|proc\.)\b/iu', $value) === 1) {
                        $fail('Tekst plakietki nie może zawierać znaku procentu ani rabatów procentowych.');
                    }
                    if (preg_match('/najtani/iu', $value) === 1) {
                        $fail('Tekst plakietki powinien być rzeczowy, bez haseł typu „najtaniej”.');
                    }
                },
            ],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'min_discount_percent' => ['nullable', 'integer', 'min:1', 'max:99'],
        ], [
            'slug.regex' => 'Adres (slug) może zawierać wyłącznie małe litery a–z, cyfry i myślniki.',
            'ends_at.after' => 'Koniec kampanii musi przypadać po jej początku.',
        ], [
            'name' => 'nazwa kampanii',
            'slug' => 'adres (slug)',
            'description' => 'opis kampanii',
            'badge_text' => 'tekst plakietki',
            'starts_at' => 'początek kampanii',
            'ends_at' => 'koniec kampanii',
            'min_discount_percent' => 'minimalna obniżka',
        ])->validate();

        if (! $endsAt->gt($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'Koniec kampanii musi przypadać po jej początku.']);
        }

        return DB::transaction(function () use ($actor, $campaign, $slug, $name, $description, $badgeText, $startsAt, $endsAt, $minDiscount): Campaign {
            $isNew = $campaign === null;

            if ($campaign !== null) {
                $campaign = Campaign::lockForUpdate()->findOrFail($campaign->id);

                if ($campaign->state === CampaignState::Ended) {
                    throw ValidationException::withMessages(['state' => 'Zakończonej kampanii nie można edytować.']);
                }

                if ($campaign->state === CampaignState::Published) {
                    if ($slug !== $campaign->slug) {
                        throw ValidationException::withMessages(['slug' => 'Nie można zmienić adresu (slug) opublikowanej kampanii.']);
                    }
                    if ($startsAt->gt($campaign->starts_at)) {
                        throw ValidationException::withMessages(['starts_at' => 'Nie można przesunąć początku opublikowanej kampanii na późniejszy termin.']);
                    }
                    if ($endsAt->lt($campaign->ends_at)) {
                        throw ValidationException::withMessages(['ends_at' => 'Nie można skrócić czasu trwania opublikowanej kampanii.']);
                    }
                    $oldMin = $campaign->min_discount_percent ?? 0;
                    $newMin = $minDiscount ?? 0;
                    if ($newMin > $oldMin) {
                        throw ValidationException::withMessages(['min_discount_percent' => 'Nie można podnieść minimalnej obniżki opublikowanej kampanii.']);
                    }
                }
            } else {
                $campaign = new Campaign([
                    'state' => CampaignState::Draft,
                    'created_by' => $actor->id,
                ]);
            }

            $campaign->forceFill([
                'slug' => $slug,
                'name' => $name,
                'description' => $description,
                'badge_text' => $badgeText,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'min_discount_percent' => $minDiscount,
            ])->save();

            activity('campaigns')
                ->performedOn($campaign)
                ->causedBy($actor)
                ->event($isNew ? 'created' : 'updated')
                ->withProperties([
                    'slug' => $campaign->slug,
                    'name' => $campaign->name,
                    'badge_text' => $campaign->badge_text,
                    'starts_at' => $campaign->starts_at->toAtomString(),
                    'ends_at' => $campaign->ends_at->toAtomString(),
                    'min_discount_percent' => $campaign->min_discount_percent,
                    'state' => $campaign->state->value,
                ])
                ->log($isNew ? 'Utworzono szkic kampanii promocyjnej.' : 'Zaktualizowano kampanię promocyjną.');

            return $campaign->refresh();
        });
    }
}
