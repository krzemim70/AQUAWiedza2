<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Models\Photo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApprovePhotos
{
    public function __construct(private SavePhoto $save) {}

    /**
     * @param  list<int>  $ids
     * @param  array{author?: ?string, licence?: ?string, source_url?: ?string}  $attribution
     */
    public function handle(User $actor, array $ids, bool $requireAttribution = false, array $attribution = []): void
    {
        Gate::forUser($actor)->authorize('manage-knowledge');

        DB::transaction(function () use ($actor, $ids, $requireAttribution, $attribution): void {
            $photos = Photo::query()->whereKey($ids)->where('verified', false)
                ->orderBy('id')->lockForUpdate()->with('record')->get();

            foreach ($photos as $photo) {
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
