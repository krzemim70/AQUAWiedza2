<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\EvaluateShop;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferPhoto;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Moderacja ofert usług i ich zdjęć przez administratora. */
class ModerateServiceOffer
{
    public function __construct(
        private Settings $settings,
        private EvaluateShop $evaluate,
    ) {}

    public function approve(User $actor, ServiceOffer $offer): ServiceOffer
    {
        Gate::forUser($actor)->authorize('moderate', $offer);

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ServiceOffers);
        $maxPerShop = max(1, (int) ($config['max_per_shop'] ?? 50));

        return DB::transaction(function () use ($actor, $offer, $maxPerShop): ServiceOffer {
            $shop = Shop::query()->lockForUpdate()->findOrFail($offer->shop_id);
            $offer = ServiceOffer::query()->lockForUpdate()->findOrFail($offer->id);

            if (! in_array($offer->state, [ServiceOfferState::PendingModeration, ServiceOfferState::Rejected], true)) {
                throw ValidationException::withMessages([
                    'service_offer' => 'Zatwierdzić można wyłącznie ofertę oczekującą na moderację lub odrzuconą.',
                ]);
            }

            if (! in_array($shop->state, [ShopState::Preparation, ShopState::Active], true)) {
                throw ValidationException::withMessages([
                    'service_offer' => 'Firma jest nieaktywna lub wstrzymana.',
                ]);
            }

            if (! Location::query()->where('shop_id', $shop->id)->whereKey($offer->location_id)->where('active', true)->exists()) {
                throw ValidationException::withMessages([
                    'service_offer' => 'Lokalizacja tej oferty usługi jest nieaktywna.',
                ]);
            }

            if (! ServiceCategory::query()->whereKey($offer->category_id)->where('active', true)->exists()) {
                throw ValidationException::withMessages([
                    'service_offer' => 'Kategoria tej oferty usługi jest nieaktywna.',
                ]);
            }

            $currentCount = ServiceOffer::query()
                ->where('shop_id', $shop->id)
                ->occupyingLimit()
                ->where('id', '!=', $offer->id)
                ->count();
            if ($currentCount >= $maxPerShop) {
                throw ValidationException::withMessages([
                    'service_offer' => "Firma osiągnęła limit {$maxPerShop} opublikowanych ofert usług.",
                ]);
            }

            $offer->forceFill([
                'state' => ServiceOfferState::Published,
                'moderation_reason' => null,
                'published_at' => $offer->published_at ?? now(),
                'version' => $offer->version + 1,
            ])->save();

            $this->evaluate->handle($shop);

            activity('service_offers')
                ->performedOn($offer)
                ->causedBy($actor)
                ->event('service_offer_approved')
                ->withProperties([
                    'shop_id' => $offer->shop_id,
                    'version' => $offer->version,
                ])
                ->log('Zatwierdzono ofertę usługi w moderacji.');

            return $offer->refresh();
        });
    }

    public function reject(User $actor, ServiceOffer $offer, string $reason): ServiceOffer
    {
        Gate::forUser($actor)->authorize('moderate', $offer);

        $trimmed = trim($reason);
        Validator::make(
            ['reason' => $trimmed],
            ['reason' => ['required', 'string', 'min:3', 'max:500']],
            [],
            ['reason' => 'powód odrzucenia'],
        )->validate();

        return DB::transaction(function () use ($actor, $offer, $trimmed): ServiceOffer {
            $offer = ServiceOffer::query()->lockForUpdate()->findOrFail($offer->id);

            if (! in_array($offer->state, [ServiceOfferState::PendingModeration, ServiceOfferState::Published], true)) {
                throw ValidationException::withMessages([
                    'service_offer' => 'Odrzucić można wyłącznie ofertę oczekującą na moderację lub opublikowaną.',
                ]);
            }

            $offer->forceFill([
                'state' => ServiceOfferState::Rejected,
                'moderation_reason' => $trimmed,
                'version' => $offer->version + 1,
            ])->save();

            activity('service_offers')
                ->performedOn($offer)
                ->causedBy($actor)
                ->event('service_offer_rejected')
                ->withProperties([
                    'shop_id' => $offer->shop_id,
                    'reason' => $trimmed,
                    'version' => $offer->version,
                ])
                ->log('Odrzucono ofertę usługi w moderacji.');

            return $offer->refresh();
        });
    }

    public function approvePendingPhotos(User $actor, ServiceOffer $offer): int
    {
        Gate::forUser($actor)->authorize('moderate', $offer);

        return DB::transaction(function () use ($actor, $offer): int {
            $offer = ServiceOffer::query()->lockForUpdate()->findOrFail($offer->id);

            $updated = ServiceOfferPhoto::query()
                ->where('service_offer_id', $offer->id)
                ->where('verification_state', ServicePhotoVerificationState::Pending->value)
                ->update([
                    'verification_state' => ServicePhotoVerificationState::Approved->value,
                    'verified_by' => $actor->id,
                    'verified_at' => now(),
                ]);

            if ($updated > 0) {
                activity('service_offers')
                    ->performedOn($offer)
                    ->causedBy($actor)
                    ->event('service_offer_photos_approved')
                    ->withProperties([
                        'shop_id' => $offer->shop_id,
                        'count' => $updated,
                    ])
                    ->log('Zatwierdzono zdjęcia oferty usługi.');
            }

            return $updated;
        });
    }

    public function moderatePhoto(User $actor, ServiceOfferPhoto $photo, bool $approve): ServiceOfferPhoto
    {
        $offer = $photo->serviceOffer;
        Gate::forUser($actor)->authorize('moderate', $offer);

        return DB::transaction(function () use ($actor, $photo, $offer, $approve): ServiceOfferPhoto {
            $photo = ServiceOfferPhoto::query()->lockForUpdate()->findOrFail($photo->id);
            $state = $approve ? ServicePhotoVerificationState::Approved : ServicePhotoVerificationState::Rejected;

            $photo->forceFill([
                'verification_state' => $state,
                'verified_by' => $actor->id,
                'verified_at' => now(),
            ])->save();

            activity('service_offers')
                ->performedOn($offer)
                ->causedBy($actor)
                ->event($approve ? 'service_offer_photo_approved' : 'service_offer_photo_rejected')
                ->withProperties([
                    'shop_id' => $offer->shop_id,
                    'photo_id' => $photo->id,
                ])
                ->log($approve ? 'Zatwierdzono zdjęcie oferty usługi.' : 'Odrzucono zdjęcie oferty usługi.');

            return $photo->refresh();
        });
    }
}
