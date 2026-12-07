<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\SaveFeaturedOfferData;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Domain\Shops\Models\FeaturedOfferState;
use App\Domain\Shops\Models\FeaturedSource;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\ShopState;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy lub aktualizuje wyróżnienie „Promowane” z walidacją limitów z ustawień,
 * sprawdzeniem uprawnień (Policy) i zapisem powodu w dzienniku audytu.
 */
class SaveFeaturedOffer
{
    public function __construct(private Settings $settings) {}

    public function handle(User $actor, SaveFeaturedOfferData $data, ?FeaturedOffer $existing = null): FeaturedOffer
    {
        if ($existing === null) {
            Gate::forUser($actor)->authorize('create', FeaturedOffer::class);
        } else {
            Gate::forUser($actor)->authorize('update', $existing);
        }

        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ShopFeatured);
        $maxDays = max(1, (int) ($config['max_days'] ?? 30));
        $maxPerShop = max(1, (int) ($config['max_per_shop'] ?? 5));
        $paidEnabled = (bool) ($config['paid_enabled'] ?? false);

        $reason = trim($data->reason);
        $tz = (string) config('app.timezone');
        $startsAt = Carbon::instance($data->startsAt)->setTimezone($tz);
        $endsAt = Carbon::instance($data->endsAt)->setTimezone($tz);

        Validator::make(
            [
                'offer_id' => $data->offerId,
                'priority' => $data->priority,
                'reason' => $reason,
            ],
            [
                'offer_id' => ['required', 'integer', 'exists:shop_offers,id'],
                'priority' => ['required', 'integer', 'min:-1000', 'max:10000'],
                'reason' => ['required', 'string', 'min:3', 'max:500'],
            ],
            [],
            [
                'offer_id' => 'oferta',
                'priority' => 'priorytet',
                'reason' => 'powód wyróżnienia',
            ],
        )->validate();

        if ($data->source === FeaturedSource::Paid && ! $paidEnabled) {
            throw ValidationException::withMessages([
                'source' => 'Płatne wyróżnienia sklepów są obecnie wyłączone w ustawieniach.',
            ]);
        }

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'Data zakończenia musi być późniejsza niż data rozpoczęcia.',
            ]);
        }

        if (($endsAt->getTimestamp() - $startsAt->getTimestamp()) > ($maxDays * 86400)) {
            throw ValidationException::withMessages([
                'ends_at' => "Okres promowania nie może przekraczać {$maxDays} dni.",
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $data,
            $existing,
            $startsAt,
            $endsAt,
            $reason,
            $maxPerShop,
        ): FeaturedOffer {
            $isNew = $existing === null;
            $old = null;

            if ($existing !== null) {
                $featured = FeaturedOffer::query()->lockForUpdate()->findOrFail($existing->id);
                $old = self::auditSnapshot($featured);
            } else {
                $featured = new FeaturedOffer;
            }

            $offer = Offer::query()->with(['shop', 'location'])->lockForUpdate()->findOrFail($data->offerId);

            if ($data->state === FeaturedOfferState::Active) {
                if ($offer->state !== OfferState::Published || $offer->shop->state !== ShopState::Active || ! $offer->location->active) {
                    throw ValidationException::withMessages([
                        'offer_id' => 'Można promować wyłącznie opublikowaną ofertę aktywnego sklepu w czynnej placówce.',
                    ]);
                }

                $activeQuery = FeaturedOffer::query()
                    ->where('shop_id', $offer->shop_id)
                    ->where('state', FeaturedOfferState::Active->value)
                    ->where('ends_at', '>', now());

                if (! $isNew) {
                    $activeQuery->whereKeyNot($featured->id);
                }

                $activeCount = $activeQuery->lockForUpdate()->count();

                if ($activeCount >= $maxPerShop) {
                    throw ValidationException::withMessages([
                        'offer_id' => "Sklep osiągnął limit aktywnych ofert promowanych ({$maxPerShop}).",
                    ]);
                }
            }

            $featured->fill([
                'offer_id' => $offer->id,
                'shop_id' => $offer->shop_id,
                'placement' => $data->placement,
                'source' => $data->source,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'priority' => $data->priority,
                'state' => $data->state,
                'created_by' => $isNew ? $actor->id : $featured->created_by,
                'reason' => $reason,
            ]);
            $featured->save();

            $event = $isNew
                ? 'created'
                : ($data->state === FeaturedOfferState::Ended ? 'ended' : 'updated');

            activity('shop_featured_offers')
                ->performedOn($featured)
                ->causedBy($actor)
                ->event($event)
                ->withProperties([
                    'reason' => $reason,
                    'old' => $old,
                    'new' => self::auditSnapshot($featured),
                ])
                ->log(match ($event) {
                    'created' => 'Dodano wyróżnienie oferty (Promowane).',
                    'ended' => 'Zakończono wyróżnienie oferty (Promowane).',
                    default => 'Zaktualizowano wyróżnienie oferty (Promowane).',
                });

            return $featured->refresh();
        });
    }

    /** @return array<string, mixed> */
    private static function auditSnapshot(FeaturedOffer $featured): array
    {
        return [
            'offer_id' => $featured->offer_id,
            'shop_id' => $featured->shop_id,
            'placement' => $featured->placement->value,
            'source' => $featured->source->value,
            'starts_at' => $featured->starts_at->toIso8601String(),
            'ends_at' => $featured->ends_at->toIso8601String(),
            'priority' => $featured->priority,
            'state' => $featured->state->value,
            'reason' => $featured->reason,
        ];
    }
}
