<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Zapisuje nowe zdjęcie gatunku na podstawie wgranego pliku; historia wcześniejszych zdjęć pozostaje nienaruszona. */
class UploadSpeciesPhoto
{
    public function __construct(
        private SavePhoto $save,
        private ?Settings $settings = null,
    ) {}

    public function handle(UploadSpeciesPhotoData $data): Photo
    {
        if ($data->shopSubmission !== null) {
            Gate::forUser($data->actor)->authorize('submitByShop', [Photo::class, $data->shopSubmission->shopId]);
        } else {
            Gate::forUser($data->actor)->authorize('create', Photo::class);
        }

        $author = self::normalize($data->author);
        $licence = self::normalize($data->licence);
        $sourceUrl = self::normalize($data->sourceUrl);

        Validator::make([
            'file_path' => $data->filePath,
            'author' => $author,
            'licence' => $licence,
            'source_url' => $sourceUrl,
            'is_test' => $data->isTest,
        ], [
            'file_path' => ['required', 'string', 'max:512'],
            'author' => [$data->isTest ? 'nullable' : 'required', 'string', 'max:255'],
            'licence' => [$data->isTest ? 'nullable' : 'required', 'string', 'max:255'],
            'source_url' => ['nullable', 'string', 'max:512'],
            'is_test' => ['boolean'],
        ], [
            'author.required' => 'Podaj autora dla zdjęcia zweryfikowanego.',
            'licence.required' => 'Podaj licencję dla zdjęcia zweryfikowanego.',
        ])->validate();

        $disk = Storage::disk('public');
        if ($disk->exists($data->filePath)) {
            $settings = $this->settings ?? app(Settings::class);
            $rawMaxMb = $settings->get(SettingKey::SpeciesPhotoMaxMb);
            $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
            if ($disk->size($data->filePath) > $maxMb * 1024 * 1024) {
                throw ValidationException::withMessages([
                    'file_path' => ['Plik jest za duży.'],
                ]);
            }

            /** @var list<string> $allowedMimes */
            $allowedMimes = $settings->get(SettingKey::SpeciesPhotoAllowedMimes);
            $imageInfo = @getimagesize($disk->path($data->filePath));
            $detectedMime = is_array($imageInfo) ? strtolower($imageInfo['mime']) : null;
            if ($detectedMime === null) {
                $mimeFromDisk = $disk->mimeType($data->filePath);
                $detectedMime = is_string($mimeFromDisk) ? strtolower($mimeFromDisk) : null;
            }
            if ($detectedMime === 'image/jpg') {
                $detectedMime = 'image/jpeg';
            }

            if ($detectedMime === null || ! in_array($detectedMime, $allowedMimes, true)) {
                throw ValidationException::withMessages([
                    'file_path' => ['Niedozwolony typ pliku zdjęcia.'],
                ]);
            }
        }

        return $this->save->handle($data->actor, $data->record, [
            'file_path' => $data->filePath,
            'url' => '/storage/'.ltrim($data->filePath, '/'),
            'source_url' => $sourceUrl,
            'author' => $author,
            'licence' => $licence,
            'verified' => ! $data->isTest,
            'is_test' => $data->isTest,
        ], shopSubmission: $data->shopSubmission);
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
