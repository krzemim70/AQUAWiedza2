<?php

namespace App\Domain\KnowledgeBase\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zgłoszenie błędnego zdjęcia katalogu przez użytkownika.
 *
 * @property int $id
 * @property int $photo_id
 * @property int|null $user_id
 * @property PhotoReportReason $reason
 * @property string|null $description
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Photo $photo
 * @property-read User|null $reporter
 */
#[Table('catalog_photo_reports')]
#[Fillable(['photo_id', 'user_id', 'reason', 'description'])]
class PhotoReport extends Model
{
    protected function casts(): array
    {
        return [
            'reason' => PhotoReportReason::class,
        ];
    }

    /** @return BelongsTo<Photo, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
