<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Data\ShopPhotoSubmissionData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\KnowledgeBase\TextNormalizer;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Dodanie lub zmiana zdjęcia rekordu i jego metadanych. Weryfikacja zapisuje datę; pliki sprawdza wg ustawień. */
class SavePhoto
{
    public function __construct(
        private ?CreatorBundle $creatorBundle = null,
        private ?Settings $settings = null,
    ) {}

    /** @param array{url?: ?string, file_path?: ?string, source_url?: ?string, author?: ?string, licence?: ?string, verified?: bool, is_test?: bool} $data */
    public function handle(
        User $actor,
        Record $record,
        array $data,
        ?Photo $photo = null,
        ?ShopPhotoSubmissionData $shopSubmission = null,
    ): Photo {
        if ($shopSubmission !== null) {
            Gate::forUser($actor)->authorize('submitByShop', [Photo::class, $shopSubmission->shopId]);
        } elseif ($photo !== null) {
            Gate::forUser($actor)->authorize('update', $photo);
        } else {
            Gate::forUser($actor)->authorize('create', Photo::class);
        }

        $data = Validator::make($data, [
            'url' => ['nullable', 'string', 'max:512', 'required_without:file_path'],
            'file_path' => ['nullable', 'string', 'max:512', 'required_without:url'],
            'source_url' => ['nullable', 'string', 'max:512'],
            'author' => ['nullable', 'string', 'max:255'],
            'licence' => ['nullable', 'string', 'max:255'],
            'verified' => ['boolean'],
            'is_test' => ['boolean'],
        ], ['required_without' => 'Podaj adres URL albo ścieżkę pliku.'])->validate();

        if (isset($data['author']) && is_string($data['author'])) {
            $trimmedAuthor = trim(TextNormalizer::normalize($data['author']));
            $data['author'] = $trimmedAuthor === '' ? null : $trimmedAuthor;
        }
        if (isset($data['licence']) && is_string($data['licence'])) {
            $trimmedLicence = trim(TextNormalizer::normalize($data['licence']));
            $data['licence'] = $trimmedLicence === '' ? null : $trimmedLicence;
        }

        if (filled($data['file_path'] ?? null)) {
            $this->validateStoredFile((string) $data['file_path']);
        }

        return DB::transaction(function () use ($actor, $record, $data, $photo, $shopSubmission) {
            $photo ??= new Photo(['record_id' => $record->id]);
            $verified = $shopSubmission !== null ? false : (bool) ($data['verified'] ?? false);
            $verifiedAt = $verified ? ($photo->verified_at ?? now()) : null;
            $isTest = ($verified || $shopSubmission !== null)
                ? false
                : (bool) ($data['is_test'] ?? ($photo->exists ? $photo->is_test : false));

            if (blank($data['url'] ?? null) && filled($data['file_path'] ?? null)) {
                $data['url'] = '/storage/'.ltrim((string) $data['file_path'], '/');
            }

            $photo->fill($data)->fill([
                'verified' => $verified,
                'verified_at' => $verifiedAt,
                'is_test' => $isTest,
            ]);

            if ($shopSubmission !== null) {
                $photo->fill([
                    'shop_id' => $shopSubmission->shopId,
                    'shop_name' => $shopSubmission->shopName,
                    'shop_status' => $shopSubmission->status,
                    'shop_description' => $shopSubmission->description,
                    'shop_declaration_text' => $shopSubmission->declarationText,
                    'shop_declared_at' => $shopSubmission->declaredAt,
                    'shop_terms_version' => $shopSubmission->termsVersion,
                    'submitted_by' => $actor->id,
                ]);
            } elseif ($photo->exists && $photo->isFromShop() && $verified) {
                $photo->fill(['shop_status' => ShopPhotoStatus::Approved]);
            }

            $photo->save();

            activity()->performedOn($record)->causedBy($actor)->withProperties([
                'photo' => $photo->id,
                'shop_id' => $photo->shop_id,
            ])->log($shopSubmission !== null ? 'Dodano zdjęcie katalogu od sklepu.' : 'Zapisano metadane zdjęcia katalogu.');

            DB::afterCommit(fn () => ($this->creatorBundle ?? app(CreatorBundle::class))->rebuild());

            return $photo;
        });
    }

    private function validateStoredFile(string $filePath): void
    {
        $disk = Storage::disk('public');
        if (! $disk->exists($filePath)) {
            return;
        }

        $settings = $this->settings ?? app(Settings::class);
        $rawMaxMb = $settings->get(SettingKey::SpeciesPhotoMaxMb);
        $maxMb = is_numeric($rawMaxMb) ? max(1, (int) $rawMaxMb) : 12;
        if ($disk->size($filePath) > $maxMb * 1024 * 1024) {
            throw ValidationException::withMessages([
                'file_path' => ['Plik jest za duży.'],
            ]);
        }

        /** @var list<string> $allowedMimes */
        $allowedMimes = $settings->get(SettingKey::SpeciesPhotoAllowedMimes);
        $imageInfo = @getimagesize($disk->path($filePath));
        $detectedMime = is_array($imageInfo) ? strtolower($imageInfo['mime']) : null;
        if ($detectedMime === null) {
            $mimeFromDisk = $disk->mimeType($filePath);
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
}
