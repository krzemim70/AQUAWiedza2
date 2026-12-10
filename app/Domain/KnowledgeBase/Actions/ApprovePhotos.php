<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApprovePhotos
{
    public function __construct(
        private SavePhoto $save,
        private ?PanelAlerts $alerts = null,
    ) {}

    /**
     * @param  list<int>  $ids
     * @param  array{author?: ?string, licence?: ?string, source_url?: ?string}  $attribution
     */
    public function handle(User $actor, array $ids, bool $requireAttribution = false, array $attribution = []): void
    {
        Gate::forUser($actor)->authorize('manage', Photo::class);

        DB::transaction(function () use ($actor, $ids, $requireAttribution, $attribution): void {
            $photos = Photo::query()
                ->whereKey($ids)
                ->where('verified', false)
                ->where(fn ($q) => $q->whereNull('shop_status')->orWhere('shop_status', '!=', ShopPhotoStatus::Rejected->value))
                ->orderBy('id')
                ->lockForUpdate()
                ->with('record.activeEntry')
                ->get();

            foreach ($photos as $photo) {
                Gate::forUser($actor)->authorize('verify', $photo);

                $author = self::clean($attribution['author'] ?? $photo->author);
                $licence = self::clean($attribution['licence'] ?? $photo->licence);
                $sourceUrl = array_key_exists('source_url', $attribution)
                    ? self::clean($attribution['source_url'])
                    : $photo->source_url;

                if ($requireAttribution && ($author === null || $licence === null)) {
                    throw ValidationException::withMessages([
                        'author' => $author === null ? ['Podaj autora przed zatwierdzeniem zdjęcia.'] : [],
                        'licence' => $licence === null ? ['Podaj licencję przed zatwierdzeniem zdjęcia.'] : [],
                    ]);
                }

                $this->save->handle($actor, $photo->record, [
                    'url' => $photo->url,
                    'file_path' => $photo->file_path,
                    'source_url' => $sourceUrl,
                    'author' => $author,
                    'licence' => $licence,
                    'verified' => true,
                    'is_test' => false,
                ], $photo);

                if ($photo->shop_id !== null) {
                    $label = $photo->record->activeEntry?->label() ?? $photo->record->legacy_id;
                    ($this->alerts ?? app(PanelAlerts::class))->shopPhotoApproved($photo->shop_id, $photo->id, $label);
                }
            }
        });
    }

    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
