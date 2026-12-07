<?php

namespace App\Domain\Shops\Services\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zdjęcie przypisane do oferty usługi wraz ze statusem weryfikacji.
 *
 * @property int $id
 * @property int $service_offer_id
 * @property string $path
 * @property string|null $alt_text
 * @property int $sort_order
 * @property ServicePhotoVerificationState $verification_state
 * @property int|null $verified_by
 * @property Carbon|null $verified_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ServiceOffer $serviceOffer
 * @property-read User|null $verifier
 */
#[Table('service_offer_photos')]
#[Fillable([
    'service_offer_id',
    'path',
    'alt_text',
    'sort_order',
    'verification_state',
    'verified_by',
    'verified_at',
])]
class ServiceOfferPhoto extends Model
{
    protected $attributes = [
        'sort_order' => 0,
        'verification_state' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'service_offer_id' => 'integer',
            'sort_order' => 'integer',
            'verification_state' => ServicePhotoVerificationState::class,
            'verified_by' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ServiceOffer, $this> */
    public function serviceOffer(): BelongsTo
    {
        return $this->belongsTo(ServiceOffer::class, 'service_offer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
