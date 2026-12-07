<?php

namespace App\Domain\Shops\Services\Models;

use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Zgłoszenie zapytania/zamówienia usługi akwarystycznej (gość lub zalogowany klient).
 *
 * @property int $id
 * @property string $public_id
 * @property int $service_offer_id
 * @property int $shop_id
 * @property int|null $user_id
 * @property ServiceRequestState $state
 * @property string $service_title
 * @property int $price_from_grosze
 * @property int|null $price_to_grosze
 * @property ServicePriceUnit $price_unit
 * @property ServiceMode $service_mode
 * @property string $city
 * @property Carbon|null $preferred_date
 * @property string|null $preferred_time_note
 * @property int|null $tank_volume_l
 * @property string|null $description
 * @property string|null $rejection_reason
 * @property string|null $cancellation_reason
 * @property Carbon|null $consent_accepted_at
 * @property string|null $email_hash
 * @property int $version
 * @property Carbon|null $decided_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $pseudonymize_at
 * @property Carbon|null $pseudonymized_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ServiceOffer $offer
 * @property-read Shop $shop
 * @property-read User|null $customer
 * @property-read ServiceRequestContact|null $contact
 * @property-read Collection<int, ServiceRequestEvent> $events
 * @property-read Collection<int, ServiceRequestMessage> $messages
 */
#[Table('service_requests')]
class ServiceRequest extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'state' => 'new',
        'version' => 1,
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $request): void {
            $rawPublicId = $request->getAttribute('public_id');
            if (! is_string($rawPublicId) || $rawPublicId === '') {
                $request->public_id = 'srv_'.Str::ulid()->toBase32();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'service_offer_id' => 'integer',
            'shop_id' => 'integer',
            'user_id' => 'integer',
            'state' => ServiceRequestState::class,
            'price_from_grosze' => 'integer',
            'price_to_grosze' => 'integer',
            'price_unit' => ServicePriceUnit::class,
            'service_mode' => ServiceMode::class,
            'preferred_date' => 'date',
            'tank_volume_l' => 'integer',
            'consent_accepted_at' => 'datetime',
            'version' => 'integer',
            'decided_at' => 'datetime',
            'finished_at' => 'datetime',
            'pseudonymize_at' => 'datetime',
            'pseudonymized_at' => 'datetime',
        ];
    }

    /** Kontakt i treści wolnym tekstem znikają po terminie także wtedy, gdy zadanie harmonogramu jeszcze się nie wykonało. */
    public function contactVisible(): bool
    {
        return $this->pseudonymized_at === null && ($this->pseudonymize_at === null || $this->pseudonymize_at->isFuture());
    }

    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    /** @return BelongsTo<ServiceOffer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(ServiceOffer::class, 'service_offer_id');
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<User, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasOne<ServiceRequestContact, $this> */
    public function contact(): HasOne
    {
        return $this->hasOne(ServiceRequestContact::class, 'request_id');
    }

    /** @return HasMany<ServiceRequestEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(ServiceRequestEvent::class, 'request_id')->orderBy('id');
    }

    /** @return HasMany<ServiceRequestMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(ServiceRequestMessage::class, 'request_id')->orderBy('id');
    }
}
