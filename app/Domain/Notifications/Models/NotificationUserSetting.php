<?php

namespace App\Domain\Notifications\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $user_id
 * @property bool $quiet_hours_enabled
 * @property string|null $quiet_hours_start
 * @property string|null $quiet_hours_end
 * @property int|null $daily_limit
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['user_id', 'quiet_hours_enabled', 'quiet_hours_start', 'quiet_hours_end', 'daily_limit'])]
class NotificationUserSetting extends Model
{
    protected $table = 'notification_user_settings';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quiet_hours_enabled' => 'boolean',
            'daily_limit' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
