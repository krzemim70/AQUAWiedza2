<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Services\Data\ServiceOfferData;
use App\Domain\Shops\Services\Data\ServiceOfferPhotoData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferPhoto;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy szkic oferty usługi lub aktualizuje jej treść, cenę, zasięg i zdjęcia.
 */
class SaveServiceOffer
{
    public function __construct(private Settings $settings) {}

    public function handle(User $actor, Shop $shop, ServiceOfferData $data, ?ServiceOffer $offer = null): ServiceOffer
    {
        if ($offer !== null) {
            if ($offer->shop_id !== $shop->id) {
                throw new AuthorizationException('Brak dostępu do tej oferty usługi.');
            }
            Gate::forUser($actor)->authorize('update', $offer);
        } else {
            Gate::forUser($actor)->authorize('create', [ServiceOffer::class, $shop]);
        }

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ServiceOffers);
        $minPrice = max(1, (int) ($config['min_price_grosze'] ?? 100));
        $maxPrice = max($minPrice, (int) ($config['max_price_grosze'] ?? 10000000));
        $maxRadiusKm = max(1, (int) ($config['max_radius_km'] ?? 150));
        $maxPhotos = max(1, (int) ($config['max_photos'] ?? 6));
        $photoMaxMb = max(1, (int) ($config['photo_max_mb'] ?? 5));
        $moderationEnabled = (bool) ($config['moderation_enabled'] ?? false);

        $title = trim($data->title);
        $description = trim($data->description);
        $leadTimeLabel = self::trimmedOrNull($data->leadTimeLabel);
        $includesOnsite = $data->serviceMode->includesOnsite();
        $serviceRadiusKm = $includesOnsite ? $data->serviceRadiusKm : null;
        $travelFeeGrosze = $includesOnsite ? $data->travelFeeGrosze : null;

        Validator::make(
            [
                'location_id' => $data->locationId,
                'category_id' => $data->categoryId,
                'title' => $title,
                'description' => $description,
                'price_from_grosze' => $data->priceFromGrosze,
                'price_to_grosze' => $data->priceToGrosze,
                'service_radius_km' => $serviceRadiusKm,
                'travel_fee_grosze' => $travelFeeGrosze,
                'lead_time_label' => $leadTimeLabel,
            ],
            [
                'location_id' => ['required', 'integer', 'min:1'],
                'category_id' => ['required', 'integer', 'exists:service_categories,id'],
                'title' => ['required', 'string', 'min:3', 'max:160'],
                'description' => ['required', 'string', 'min:10', 'max:10000'],
                'price_from_grosze' => ['required', 'integer', "min:{$minPrice}", "max:{$maxPrice}"],
                'price_to_grosze' => ['nullable', 'integer', 'gte:price_from_grosze', "max:{$maxPrice}"],
                'service_radius_km' => $includesOnsite
                    ? ['required', 'integer', 'min:1', "max:{$maxRadiusKm}"]
                    : ['nullable'],
                'travel_fee_grosze' => $includesOnsite
                    ? ['nullable', 'integer', 'min:0', "max:{$maxPrice}"]
                    : ['nullable'],
                'lead_time_label' => ['nullable', 'string', 'max:80'],
            ],
            [
                'price_to_grosze.gte' => 'Cena maksymalna nie może być niższa od ceny początkowej.',
                'service_radius_km.required' => 'Podaj promień dojazdu dla usługi z dojazdem.',
                'service_radius_km.max' => "Maksymalny dopuszczalny promień dojazdu to {$maxRadiusKm} km.",
            ],
            [
                'location_id' => 'lokalizacja',
                'category_id' => 'kategoria usług',
                'title' => 'tytuł usługi',
                'description' => 'opis usługi',
                'price_from_grosze' => 'cena od',
                'price_to_grosze' => 'cena do',
                'service_radius_km' => 'promień dojazdu',
                'travel_fee_grosze' => 'opłata za dojazd',
                'lead_time_label' => 'czas realizacji',
            ],
        )->validate();

        $normalizedPhotos = null;
        if ($data->photos !== null) {
            $normalizedPhotos = $this->validatePhotos($data->photos, $maxPhotos, $photoMaxMb);
        }

        $slug = Str::limit(Str::slug($title), 180, '');
        if ($slug === '') {
            $slug = 'usluga';
        }

        return DB::transaction(function () use (
            $actor,
            $shop,
            $data,
            $offer,
            $title,
            $slug,
            $description,
            $serviceRadiusKm,
            $travelFeeGrosze,
            $leadTimeLabel,
            $normalizedPhotos,
            $moderationEnabled,
        ): ServiceOffer {
            Shop::query()->lockForUpdate()->findOrFail($shop->id);

            $locationActive = Location::query()
                ->where('shop_id', $shop->id)
                ->whereKey($data->locationId)
                ->where('active', true)
                ->exists();
            if (! $locationActive) {
                throw ValidationException::withMessages([
                    'location_id' => 'Wybierz czynną placówkę swojej firmy.',
                ]);
            }

            $category = ServiceCategory::query()->find($data->categoryId);
            $categoryAllowed = $category !== null && (
                $category->active || ($offer !== null && $offer->category_id === $category->id)
            );
            if (! $categoryAllowed) {
                throw ValidationException::withMessages([
                    'category_id' => 'Wybierz aktywną kategorię usług.',
                ]);
            }

            $isNew = $offer === null;
            if ($offer === null) {
                $offer = new ServiceOffer([
                    'shop_id' => $shop->id,
                    'state' => ServiceOfferState::Draft,
                    'version' => 1,
                ]);
            } else {
                $offer = ServiceOffer::query()
                    ->where('shop_id', $shop->id)
                    ->lockForUpdate()
                    ->findOrFail($offer->id);
                $offer->version++;

                if ($offer->state === ServiceOfferState::Rejected) {
                    $offer->state = ServiceOfferState::Draft;
                    $offer->moderation_reason = null;
                } elseif ($offer->state === ServiceOfferState::Published && $moderationEnabled) {
                    $offer->state = ServiceOfferState::PendingModeration;
                    $offer->moderation_reason = null;
                }
            }

            $offer->forceFill([
                'shop_id' => $shop->id,
                'location_id' => $data->locationId,
                'category_id' => $data->categoryId,
                'title' => $title,
                'slug' => $slug,
                'description' => $description,
                'price_from_grosze' => $data->priceFromGrosze,
                'price_to_grosze' => $data->priceToGrosze,
                'price_unit' => $data->priceUnit,
                'service_mode' => $data->serviceMode,
                'service_radius_km' => $serviceRadiusKm,
                'travel_fee_grosze' => $travelFeeGrosze,
                'lead_time_label' => $leadTimeLabel,
            ])->save();

            if ($normalizedPhotos !== null) {
                $this->syncPhotos($offer, $normalizedPhotos);
            }

            activity('service_offers')
                ->performedOn($offer)
                ->causedBy($actor)
                ->event($isNew ? 'service_offer_created' : 'service_offer_updated')
                ->withProperties([
                    'shop_id' => $offer->shop_id,
                    'category_id' => $offer->category_id,
                    'title' => $offer->title,
                    'state' => $offer->state->value,
                    'version' => $offer->version,
                ])
                ->log($isNew ? 'Utworzono ofertę usługi.' : 'Zaktualizowano ofertę usługi.');

            return $offer->refresh();
        });
    }

    /**
     * @param  list<ServiceOfferPhotoData>  $photos
     * @return list<array{id: int|null, path: string, alt_text: string|null, sort_order: int}>
     */
    private function validatePhotos(array $photos, int $maxPhotos, int $photoMaxMb): array
    {
        if (count($photos) > $maxPhotos) {
            throw ValidationException::withMessages([
                'photos' => "Możesz dodać maksymalnie {$maxPhotos} zdjęć do oferty usługi.",
            ]);
        }

        $disk = Storage::disk('public');
        $maxBytes = $photoMaxMb * 1024 * 1024;
        $normalized = [];

        foreach ($photos as $index => $photo) {
            $path = trim($photo->path);
            if ($path === '' || mb_strlen($path) > 512 || str_contains($path, '..')) {
                throw ValidationException::withMessages([
                    'photos' => 'Ścieżka jednego ze zdjęć jest nieprawidłowa.',
                ]);
            }

            $altText = self::trimmedOrNull($photo->altText);
            if ($altText !== null && mb_strlen($altText) > 255) {
                throw ValidationException::withMessages([
                    'photos' => 'Tekst alternatywny zdjęcia może mieć maksymalnie 255 znaków.',
                ]);
            }

            if ($disk->exists($path) && $disk->size($path) > $maxBytes) {
                throw ValidationException::withMessages([
                    'photos' => "Rozmiar zdjęcia nie może przekraczać {$photoMaxMb} MB.",
                ]);
            }

            $normalized[] = [
                'id' => $photo->id,
                'path' => $path,
                'alt_text' => $altText,
                'sort_order' => $photo->sortOrder > 0 ? $photo->sortOrder : $index,
            ];
        }

        return $normalized;
    }

    /**
     * @param  list<array{id: int|null, path: string, alt_text: string|null, sort_order: int}>  $photos
     */
    private function syncPhotos(ServiceOffer $offer, array $photos): void
    {
        $requiresApproval = (bool) $this->settings->get(SettingKey::ShopPhotosRequireApproval);
        $existing = $offer->photos()->get();
        $existingById = $existing->keyBy('id');
        $existingByPath = $existing->keyBy('path');
        $keptIds = [];

        foreach ($photos as $index => $item) {
            $current = null;
            if ($item['id'] !== null && $existingById->has($item['id'])) {
                $candidate = $existingById->get($item['id']);
                if ($candidate instanceof ServiceOfferPhoto && $candidate->path === $item['path']) {
                    $current = $candidate;
                }
            } elseif ($existingByPath->has($item['path'])) {
                $candidate = $existingByPath->get($item['path']);
                if ($candidate instanceof ServiceOfferPhoto && ! in_array($candidate->id, $keptIds, true)) {
                    $current = $candidate;
                }
            }

            if ($current !== null) {
                $current->forceFill([
                    'alt_text' => $item['alt_text'],
                    'sort_order' => $index,
                ])->save();
                $keptIds[] = $current->id;

                continue;
            }

            $created = ServiceOfferPhoto::query()->create([
                'service_offer_id' => $offer->id,
                'path' => $item['path'],
                'alt_text' => $item['alt_text'],
                'sort_order' => $index,
                'verification_state' => $requiresApproval
                    ? ServicePhotoVerificationState::Pending
                    : ServicePhotoVerificationState::Approved,
                'verified_by' => null,
                'verified_at' => $requiresApproval ? null : now(),
            ]);
            $keptIds[] = $created->id;
        }

        $query = ServiceOfferPhoto::query()->where('service_offer_id', $offer->id);
        if ($keptIds !== []) {
            $query->whereNotIn('id', $keptIds);
        }
        $query->delete();
    }

    private static function trimmedOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
