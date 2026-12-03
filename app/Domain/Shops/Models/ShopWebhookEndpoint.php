<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Konfiguracja wychodzącego endpointu webhooków sklepu wraz z szyfrowanymi sekretami podpisu HMAC-SHA256.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $url
 * @property string $signing_secret_encrypted
 * @property string|null $previous_secret_encrypted
 * @property Carbon|null $previous_secret_expires_at
 * @property list<string> $events
 * @property bool $active
 * @property int $consecutive_failures
 * @property Carbon|null $disabled_at
 * @property string|null $disabled_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Shop $shop
 */
#[Table('shop_webhook_endpoints')]
class ShopWebhookEndpoint extends Model
{
    protected $guarded = [];

    protected $hidden = [
        'signing_secret_encrypted',
        'previous_secret_encrypted',
    ];

    protected $attributes = [
        'active' => true,
        'consecutive_failures' => 0,
    ];

    protected function casts(): array
    {
        return [
            'signing_secret_encrypted' => 'encrypted',
            'previous_secret_encrypted' => 'encrypted',
            'previous_secret_expires_at' => 'datetime:Y-m-d H:i:s.u',
            'events' => 'array',
            'active' => 'boolean',
            'consecutive_failures' => 'integer',
            'disabled_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    public function subscribesTo(ShopWebhookEvent $event): bool
    {
        if ($event === ShopWebhookEvent::Ping) {
            return true;
        }

        return in_array($event->value, $this->events, true);
    }

    public function hasActivePreviousSecret(): bool
    {
        return $this->previous_secret_encrypted !== null
            && $this->previous_secret_expires_at !== null
            && $this->previous_secret_expires_at->isFuture();
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return HasMany<ShopWebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(ShopWebhookDelivery::class, 'endpoint_id')->latest('id');
    }
}
