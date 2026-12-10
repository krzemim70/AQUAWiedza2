<?php

namespace App\Domain\Notifications\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zarejestrowane urządzenie mobilne do powiadomień push (Expo Push API), powiązane z kontem i tokenem API.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $personal_access_token_id
 * @property string $expo_token
 * @property string $token_hash
 * @property MobilePushPlatform $platform
 * @property string $device_name
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Table('mobile_push_devices')]
#[Fillable([
    'user_id',
    'personal_access_token_id',
    'expo_token',
    'token_hash',
    'platform',
    'device_name',
    'last_used_at',
])]
class MobilePushDevice extends Model
{
    public static function hashToken(string $expoToken): string
    {
        return hash('sha256', trim($expoToken));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'personal_access_token_id' => 'integer',
            'platform' => MobilePushPlatform::class,
            'last_used_at' => 'datetime',
        ];
    }

    /** @param Builder<MobilePushDevice> $query */
    public function scopeOwnedBy(Builder $query, User $user): void
    {
        $query->where('user_id', $user->id);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
