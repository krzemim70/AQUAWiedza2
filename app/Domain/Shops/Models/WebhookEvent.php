<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Rejestr odebranych webhooków operatora płatności (`UNIQUE(provider, event_id)` gwarantuje idempotencję).
 *
 * @property int $id
 * @property string $provider
 * @property string $event_id
 * @property string|null $provider_tx_id
 * @property string $event_type
 * @property array<string, mixed> $payload
 * @property string $status
 * @property string|null $error_message
 * @property Carbon $received_at
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Table('shop_webhook_events')]
class WebhookEvent extends Model
{
    public const STATUS_PROCESSED = 'processed';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'received_at' => 'datetime:Y-m-d H:i:s.u',
            'processed_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }
}
