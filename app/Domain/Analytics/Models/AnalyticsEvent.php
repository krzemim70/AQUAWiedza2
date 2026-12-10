<?php

namespace App\Domain\Analytics\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Zdarzenie telemetryczne zapisywane wyłącznie po wyrażeniu zgody na statystyki.
 *
 * @property int $id
 * @property string $event_name
 * @property Carbon $occurred_at
 * @property string $session_id
 * @property int|null $user_id
 * @property AnalyticsChannel $channel
 * @property string|null $app_version
 * @property array<string, scalar|null>|null $properties
 */
#[Table('analytics_events')]
#[Fillable(['event_name', 'occurred_at', 'session_id', 'user_id', 'channel', 'app_version', 'properties'])]
class AnalyticsEvent extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'channel' => AnalyticsChannel::class,
            'properties' => 'array',
        ];
    }
}
