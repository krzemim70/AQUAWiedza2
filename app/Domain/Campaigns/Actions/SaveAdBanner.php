<?php

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Data\AdBannerData;
use App\Domain\Campaigns\Models\AdBanner;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Tworzy lub aktualizuje baner reklamowy z walidacją okna czasowego, wymiarów, alt i zapisem w audycie. */
class SaveAdBanner
{
    public function __construct(
        private ?Settings $settings = null,
    ) {}

    public function handle(User $actor, AdBannerData $data, ?AdBanner $banner = null): AdBanner
    {
        if ($banner !== null) {
            Gate::forUser($actor)->authorize('update', $banner);
        } else {
            Gate::forUser($actor)->authorize('create', AdBanner::class);
        }

        $title = trim($data->title);
        $imagePath = trim($data->imagePath);
        $altText = trim($data->altText);
        $targetUrl = trim($data->targetUrl);
        $areaFilter = $data->areaFilter !== null && trim($data->areaFilter) !== ''
            ? trim($data->areaFilter)
            : null;
        $cityKey = AdBanner::normalizeCityKey($data->city);
        $tz = (string) config('app.timezone');
        $startsAt = Carbon::instance($data->startsAt)->setTimezone($tz);
        $endsAt = Carbon::instance($data->endsAt)->setTimezone($tz);

        $imageWidth = $data->imageWidth;
        $imageHeight = $data->imageHeight;

        $disk = Storage::disk('public');
        if ($imagePath !== '' && ! str_contains($imagePath, '..') && $disk->exists($imagePath)) {
            $rawMaxMb = ($this->settings ?? app(Settings::class))->get(SettingKey::SpeciesPhotoMaxMb);
            $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
            if ($disk->size($imagePath) > $maxMb * 1024 * 1024) {
                throw ValidationException::withMessages([
                    'image_path' => ['Plik banera jest za duży.'],
                ]);
            }

            if ($imageWidth === null || $imageHeight === null) {
                $fullPath = $disk->path($imagePath);
                if (is_file($fullPath)) {
                    $dimensions = @getimagesize($fullPath);
                    if (is_array($dimensions) && $dimensions[0] > 0 && $dimensions[1] > 0) {
                        $imageWidth ??= $dimensions[0];
                        $imageHeight ??= $dimensions[1];
                    }
                }
            }
        }

        Validator::make([
            'slot_id' => $data->slotId,
            'title' => $title,
            'image_path' => $imagePath,
            'image_width' => $imageWidth,
            'image_height' => $imageHeight,
            'alt_text' => $altText,
            'target_url' => $targetUrl,
            'starts_at' => $startsAt->toDateTimeString(),
            'ends_at' => $endsAt->toDateTimeString(),
            'priority' => $data->priority,
            'area_filter' => $areaFilter,
            'city_key' => $cityKey,
            'active' => $data->active,
        ], [
            'slot_id' => ['required', 'integer', 'exists:ad_slots,id'],
            'title' => ['required', 'string', 'max:160'],
            'image_path' => [
                'required',
                'string',
                'max:512',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && str_contains($value, '..')) {
                        $fail('Ścieżka pliku obrazu jest nieprawidłowa.');
                    }
                },
            ],
            'image_width' => ['required', 'integer', 'min:1', 'max:10000'],
            'image_height' => ['required', 'integer', 'min:1', 'max:10000'],
            'alt_text' => ['required', 'string', 'max:255'],
            'target_url' => [
                'required',
                'string',
                'max:512',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }

                    if (str_starts_with($value, '/')) {
                        if (str_starts_with($value, '//') || preg_match('/[\s\x00-\x1F]/', $value) === 1) {
                            $fail('Podaj poprawny adres URL (https://..., http://... lub ścieżkę względną zaczynającą się od /).');
                        }

                        return;
                    }

                    $scheme = parse_url($value, PHP_URL_SCHEME);
                    if (! in_array(is_string($scheme) ? strtolower($scheme) : '', ['http', 'https'], true)
                        || filter_var($value, FILTER_VALIDATE_URL) === false) {
                        $fail('Podaj poprawny adres URL (https://..., http://... lub ścieżkę względną zaczynającą się od /).');
                    }
                },
            ],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'priority' => ['required', 'integer', 'min:-1000', 'max:10000'],
            'area_filter' => ['nullable', 'string', Rule::in(AdBanner::ALLOWED_AREAS)],
            'city_key' => ['nullable', 'string', 'max:120'],
            'active' => ['boolean'],
        ], [
            'ends_at.after' => 'Koniec emisji musi przypadać po jej początku.',
            'alt_text.required' => 'Tekst alternatywny (alt) jest wymagany.',
            'image_width.required' => 'Podaj szerokość obrazu lub wgraj poprawny plik graficzny.',
            'image_height.required' => 'Podaj wysokość obrazu lub wgraj poprawny plik graficzny.',
        ], [
            'slot_id' => 'slot reklamowy',
            'title' => 'tytuł banera',
            'image_path' => 'obraz banera',
            'image_width' => 'szerokość obrazu',
            'image_height' => 'wysokość obrazu',
            'alt_text' => 'tekst alternatywny (alt)',
            'target_url' => 'adres docelowy',
            'starts_at' => 'początek emisji',
            'ends_at' => 'koniec emisji',
            'priority' => 'priorytet',
            'area_filter' => 'obszar katalogu',
            'city_key' => 'miasto',
            'active' => 'aktywność banera',
        ])->validate();

        if (! $endsAt->gt($startsAt)) {
            throw ValidationException::withMessages(['ends_at' => 'Koniec emisji musi przypadać po jej początku.']);
        }

        return DB::transaction(function () use (
            $actor,
            $banner,
            $data,
            $title,
            $imagePath,
            $imageWidth,
            $imageHeight,
            $altText,
            $targetUrl,
            $startsAt,
            $endsAt,
            $areaFilter,
            $cityKey,
        ): AdBanner {
            $isNew = $banner === null;

            if ($banner !== null) {
                $banner = AdBanner::lockForUpdate()->findOrFail($banner->id);
            } else {
                $banner = new AdBanner([
                    'created_by' => $actor->id,
                ]);
            }

            $banner->forceFill([
                'slot_id' => $data->slotId,
                'title' => $title,
                'image_path' => $imagePath,
                'image_width' => (int) $imageWidth,
                'image_height' => (int) $imageHeight,
                'alt_text' => $altText,
                'target_url' => $targetUrl,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'priority' => $data->priority,
                'area_filter' => $areaFilter,
                'city_key' => $cityKey,
                'active' => $data->active,
            ])->save();

            activity('campaigns')
                ->performedOn($banner)
                ->causedBy($actor)
                ->event($isNew ? 'ad_banner_created' : 'ad_banner_updated')
                ->withProperties([
                    'slot_id' => $banner->slot_id,
                    'title' => $banner->title,
                    'image_path' => $banner->image_path,
                    'image_width' => $banner->image_width,
                    'image_height' => $banner->image_height,
                    'alt_text' => $banner->alt_text,
                    'target_url' => $banner->target_url,
                    'starts_at' => $banner->starts_at->toAtomString(),
                    'ends_at' => $banner->ends_at->toAtomString(),
                    'priority' => $banner->priority,
                    'area_filter' => $banner->area_filter,
                    'city_key' => $banner->city_key,
                    'active' => $banner->active,
                ])
                ->log($isNew ? 'Utworzono baner reklamowy.' : 'Zaktualizowano baner reklamowy.');

            return $banner->refresh();
        });
    }
}
