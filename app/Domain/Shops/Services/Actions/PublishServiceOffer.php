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
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Publikuje ofertę usługi albo kieruje ją do moderacji zgodnie z ustawieniem SettingKey::ServiceOffers. */
class PublishServiceOffer
{
    public function __construct(
        private Settings $settings,
        private EvaluateShop $evaluate,
    ) {}

    public function handle(User $actor, ServiceOffer $offer): ServiceOffer
    {
        Gate::forUser($actor)->authorize('publish', $offer);

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ServiceOffers);
        $moderationEnabled = (bool) ($config['moderation_enabled'] ?? false);
        $maxPerShop = max(1, (int) ($config['max_per_shop'] ?? 50));

        return DB::transaction(function () use ($actor, $offer, $moderationEnabled, $maxPerShop): ServiceOffer {
            $shop = Shop::query()->lockForUpdate()->findOrFail($offer->shop_id);
            $offer = ServiceOffer::query()->lockForUpdate()->findOrFail($offer->id);

            $fail = static function (string $message): never {
                throw ValidationException::withMessages(['service_offer' => $message]);
            };

            if ($offer->state === ServiceOfferState::Published) {
                $fail('Oferta usługi jest już opublikowana.');
            }
            if ($offer->state === ServiceOfferState::PendingModeration) {
                $fail('Oferta usługi oczekuje już na moderację.');
            }
            if (! in_array($shop->state, [ShopState::Preparation, ShopState::Active], true)) {
                $fail('Firma nie może teraz publikować ofert usług.');
            }
            if (! Location::query()->where('shop_id', $shop->id)->whereKey($offer->location_id)->where('active', true)->exists()) {
                $fail('Lokalizacja przypisana do tej oferty usługi jest nieaktywna.');
            }
            if (! ServiceCategory::query()->whereKey($offer->category_id)->where('active', true)->exists()) {
                $fail('Kategoria usług jest nieaktywna. Wybierz aktywną kategorię przed publikacją.');
            }

            $currentCount = ServiceOffer::query()
                ->where('shop_id', $shop->id)
                ->occupyingLimit()
                ->where('id', '!=', $offer->id)
                ->count();
            if ($currentCount >= $maxPerShop) {
                $fail("Osiągnięto limit {$maxPerShop} opublikowanych ofert usług.");
            }

            if ($moderationEnabled) {
                $offer->forceFill([
                    'state' => ServiceOfferState::PendingModeration,
                    'moderation_reason' => null,
                    'version' => $offer->version + 1,
                ])->save();
            } else {
                $offer->forceFill([
                    'state' => ServiceOfferState::Published,
                    'moderation_reason' => null,
                    'published_at' => $offer->published_at ?? now(),
                    'version' => $offer->version + 1,
                ])->save();
            }

            $this->evaluate->handle($shop);

            activity('service_offers')
                ->performedOn($offer)
                ->causedBy($actor)
                ->event($moderationEnabled ? 'service_offer_submitted_for_moderation' : 'service_offer_published')
                ->withProperties([
                    'shop_id' => $offer->shop_id,
                    'state' => $offer->state->value,
                    'version' => $offer->version,
                ])
                ->log($moderationEnabled ? 'Wysłano ofertę usługi do moderacji.' : 'Opublikowano ofertę usługi.');

            return $offer->refresh();
        });
    }
}
