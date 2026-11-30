<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Data\ImportSpeciesPhotoFromUrlData;
use App\Domain\KnowledgeBase\Data\ShopPhotoSubmissionData;
use App\Domain\KnowledgeBase\Data\SubmitShopPhotoData;
use App\Domain\KnowledgeBase\Data\UploadSpeciesPhotoData;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\ShopTerms;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Zapisuje zdjęcie katalogu przesłane przez aktywny sklep wraz z oświadczeniem o prawach i wersją regulaminu. */
class SubmitShopPhoto
{
    public const DECLARATION_TEXT = 'Oświadczam, że sklep ma prawa do tego zdjęcia (jest autorem lub ma zgodę autora) i udziela Aikwarium zgody na jego wykorzystanie zgodnie z Regulaminem dla sklepów.';

    public function __construct(
        private UploadSpeciesPhoto $upload,
        private ImportSpeciesPhotoFromUrl $importFromUrl,
        private ShopTerms $shopTerms,
        private Settings $settings,
    ) {}

    public function handle(SubmitShopPhotoData $data): Photo
    {
        Gate::forUser($data->actor)->authorize('submitByShop', [Photo::class, $data->shopId]);

        $access = $this->shopTerms->canSubmitCatalogPhotos($data->actor, $data->shopId);
        if (! $access->allowed || $access->shopName === null || $access->acceptedTermsVersion === null) {
            throw new AuthorizationException($access->reason ?? 'Sklep nie spełnia warunków dodawania zdjęć.');
        }

        $sourceType = $data->sourceType === 'url' ? 'url' : 'file';
        $filePath = self::normalize($data->filePath);
        $imageUrl = self::normalize($data->imageUrl);
        $author = self::normalize($data->author) ?? $access->shopName;
        $description = self::normalize($data->description);

        Validator::make([
            'source_type' => $sourceType,
            'file_path' => $filePath,
            'image_url' => $imageUrl,
            'author' => $author,
            'description' => $description,
            'declaration_accepted' => $data->declarationAccepted,
        ], [
            'source_type' => ['required', 'in:file,url'],
            'file_path' => [$sourceType === 'file' ? 'required' : 'nullable', 'string', 'max:512'],
            'image_url' => [$sourceType === 'url' ? 'required' : 'nullable', 'string', 'max:512'],
            'author' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'declaration_accepted' => ['accepted'],
        ], [
            'file_path.required' => 'Wybierz plik zdjęcia.',
            'image_url.required' => 'Podaj adres URL zdjęcia.',
            'declaration_accepted.accepted' => 'Musisz potwierdzić oświadczenie o prawach do zdjęcia.',
        ])->validate();

        $declaredAt = now();
        $dateLabel = $declaredAt->copy()->timezone((string) config('app.display_timezone'))->format('d.m.Y');
        $licence = Str::limit(
            sprintf(
                'Zgoda sklepu %s (oświadczenie z %s, regulamin wersja %s)',
                $access->shopName,
                $dateLabel,
                $access->acceptedTermsVersion,
            ),
            255,
            '',
        );

        $requiresApproval = (bool) $this->settings->get(SettingKey::ShopPhotosRequireApproval);
        $submission = new ShopPhotoSubmissionData(
            shopId: $data->shopId,
            shopName: $access->shopName,
            termsVersion: $access->acceptedTermsVersion,
            declarationText: self::DECLARATION_TEXT,
            declaredAt: $declaredAt,
            status: $requiresApproval ? ShopPhotoStatus::Pending : ShopPhotoStatus::Approved,
            description: $description,
        );

        if ($sourceType === 'url') {
            return $this->importFromUrl->handle(new ImportSpeciesPhotoFromUrlData(
                actor: $data->actor,
                record: $data->record,
                imageUrl: (string) $imageUrl,
                author: $author,
                licence: $licence,
                sourceUrl: $imageUrl,
                isTest: false,
                shopSubmission: $submission,
            ));
        }

        return $this->upload->handle(new UploadSpeciesPhotoData(
            actor: $data->actor,
            record: $data->record,
            filePath: (string) $filePath,
            author: $author,
            licence: $licence,
            isTest: false,
            shopSubmission: $submission,
        ));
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
