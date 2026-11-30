<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Data\ReportShopPhotoData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\PhotoReport;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Zapisuje zgłoszenie błędnego zdjęcia od sklepu bez automatycznego ukrywania. */
class ReportShopPhoto
{
    public function __construct(private Settings $settings) {}

    public function handle(ReportShopPhotoData $data): PhotoReport
    {
        $description = self::normalize($data->description);

        Validator::make(
            ['description' => $description],
            ['description' => ['nullable', 'string', 'max:1000']],
        )->validate();

        $photo = Photo::query()
            ->whereKey($data->photoId)
            ->whereHas('record', fn ($q) => $q
                ->where('area', $data->area->value)
                ->where('legacy_id', $data->legacyId))
            ->first();

        $showTest = (bool) $this->settings->get(SettingKey::ShowTestPhotos);
        if ($photo === null || ! $photo->isFromShop() || ! $photo->isPubliclyVisible($showTest)) {
            throw (new ModelNotFoundException)->setModel(Photo::class, [$data->photoId]);
        }

        return DB::transaction(function () use ($data, $photo, $description): PhotoReport {
            $report = PhotoReport::create([
                'photo_id' => $photo->id,
                'user_id' => $data->actor?->id,
                'reason' => $data->reason,
                'description' => $description,
            ]);

            activity()
                ->performedOn($photo)
                ->causedBy($data->actor)
                ->withProperties(['reason' => $data->reason->value])
                ->log('Zgłoszono błędne zdjęcie.');

            return $report;
        });
    }

    private static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
