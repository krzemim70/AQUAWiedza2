<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Data\ShopPhotoSubmissionData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/** Dodanie lub zmiana metadanych zdjęcia rekordu (bez plików). Weryfikacja zapisuje datę. */
class SavePhoto
{
    public function __construct(private ?CreatorBundle $creatorBundle = null) {}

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
        } else {
            Gate::forUser($actor)->authorize('manage-knowledge');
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

        return DB::transaction(function () use ($actor, $record, $data, $photo, $shopSubmission) {
            $photo ??= new Photo(['record_id' => $record->id]);
            $verified = $shopSubmission !== null ? false : (bool) ($data['verified'] ?? false);
            $verifiedAt = $verified ? ($photo->verified_at ?? now()) : null;
            $isTest = ($verified || $shopSubmission !== null)
                ? false
                : (bool) ($data['is_test'] ?? ($photo->exists ? $photo->is_test : false));

            if (blank($data['url'] ?? null) && filled($data['file_path'] ?? null)) {
                $data['url'] = Storage::disk('public')->url((string) $data['file_path']);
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
}
