<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Pojedyncza przesyłka zdarzenia webhooka do endpointu sklepu (ze stanem ponowień i statusem HTTP).
 *
 * @property int $id
 * @property string $public_id
 * @property int $shop_id
 * @property int $endpoint_id
 * @property string $event_type
 * @property int|null $order_id
 * @property int|null $order_version
 * @property array<string, mixed> $payload
 * @property string $state
 * @property int $attempts
 * @property int|null $last_http_status
 * @property string|null $last_error
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 * @property Carbon $created_at
 * @property-read Shop $shop
 * @property-read ShopWebhookEndpoint|null $endpoint
 * @property-read Order|null $order
 */
#[Table('shop_webhook_deliveries')]
class ShopWebhookDelivery extends Model
{
    public const UPDATED_AT = null;

    public const STATE_PENDING = 'pending';

    public const STATE_DELIVERED = 'delivered';

    public const STATE_FAILED = 'failed';

    public const STATE_EXHAUSTED = 'exhausted';

    protected $guarded = [];

    protected $attributes = [
        'state' => self::STATE_PENDING,
        'attempts' => 0,
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $delivery): void {
            $rawPublicId = $delivery->getAttribute('public_id');
            if (! is_string($rawPublicId) || $rawPublicId === '') {
                $delivery->public_id = 'whd_'.Str::ulid()->toBase32();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'order_version' => 'integer',
            'payload' => 'array',
            'attempts' => 'integer',
            'last_http_status' => 'integer',
            'next_attempt_at' => 'datetime:Y-m-d H:i:s.u',
            'delivered_at' => 'datetime:Y-m-d H:i:s.u',
            'created_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<ShopWebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(ShopWebhookEndpoint::class, 'endpoint_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
