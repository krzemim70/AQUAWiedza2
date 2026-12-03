<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zapisany klucz idempotencji mutacji API sklepu (`Idempotency-Key`) wraz z utrwaloną odpowiedzią.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $endpoint
 * @property string $idempotency_key
 * @property string $request_hash
 * @property string $state
 * @property int|null $response_status
 * @property array<string, mixed>|null $response_body
 * @property Carbon $created_at
 * @property Carbon $expires_at
 * @property-read Shop $shop
 */
#[Table('shop_api_idempotency_keys')]
class ShopApiIdempotencyKey extends Model
{
    public const UPDATED_AT = null;

    public const STATE_PROCESSING = 'processing';

    public const STATE_COMPLETED = 'completed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'response_status' => 'integer',
            'response_body' => 'array',
            'created_at' => 'datetime:Y-m-d H:i:s.u',
            'expires_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
