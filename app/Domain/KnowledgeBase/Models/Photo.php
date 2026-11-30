<?php

namespace App\Domain\KnowledgeBase\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Metadane i ścieżki zdjęć rekordu. Publicznie czytać wolno zweryfikowane, a gdy ustawienie zezwala — także testowe.
 *
 * @property int $id
 * @property int $record_id
 * @property string|null $url
 * @property string|null $file_path
 * @property string|null $source_url
 * @property string|null $author
 * @property string|null $licence
 * @property bool $verified
 * @property bool $is_test
 * @property Carbon|null $verified_at
 * @property-read Record $record
 */
#[Table('catalog_photos')]
#[Fillable(['record_id', 'url', 'file_path', 'source_url', 'author', 'licence', 'verified', 'is_test', 'verified_at'])]
class Photo extends Model
{
    protected function casts(): array
    {
        return [
            'verified' => 'boolean',
            'is_test' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Record, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    public function publicUrl(): ?string
    {
        if (filled($this->url)) {
            return $this->url;
        }

        if (filled($this->file_path)) {
            return Storage::disk('public')->url($this->file_path);
        }

        return null;
    }

    /**
     * Bieżące zdjęcie ze zbioru: najnowsze zweryfikowane, a gdy go brak — najnowsze testowe.
     *
     * @param  Collection<int, Photo>  $photos
     */
    public static function currentFrom(Collection $photos, bool $includeTest = true): ?self
    {
        $verified = $photos
            ->where('verified', true)
            ->sort(fn (self $a, self $b): int => [$b->verified_at?->getTimestamp() ?? 0, $b->id] <=> [$a->verified_at?->getTimestamp() ?? 0, $a->id])
            ->first();

        if ($verified !== null) {
            return $verified;
        }

        if (! $includeTest) {
            return null;
        }

        return $photos
            ->where('verified', false)
            ->where('is_test', true)
            ->sortByDesc('id')
            ->first();
    }
}
