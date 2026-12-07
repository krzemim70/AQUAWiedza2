<?php

namespace App\Domain\Shops\Services\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Historia przejść stanów zgłoszenia usługi.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $request_id
 * @property int $request_version
 * @property ServiceRequestState|null $from_state
 * @property ServiceRequestState $to_state
 * @property string|null $reason
 * @property int|null $actor_id
 * @property Carbon $occurred_at
 * @property-read ServiceRequest $request
 * @property-read User|null $actor
 */
#[Table('service_request_events')]
class ServiceRequestEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'shop_id' => 'integer',
            'request_id' => 'integer',
            'request_version' => 'integer',
            'from_state' => ServiceRequestState::class,
            'to_state' => ServiceRequestState::class,
            'actor_id' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ServiceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
