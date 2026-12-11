<?php

namespace App\Domain\IdentityAccess\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property string|null $email
 */
#[Fillable(['user_id', 'provider', 'provider_user_id', 'email'])]
class SocialAccount extends Model
{
    public const PROVIDERS = ['google', 'apple'];

    public const LABELS = ['google' => 'Google', 'apple' => 'Apple'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
