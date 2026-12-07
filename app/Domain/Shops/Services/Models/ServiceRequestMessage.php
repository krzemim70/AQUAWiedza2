<?php

namespace App\Domain\Shops\Services\Models;

use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Wiadomość w wątku zgłoszenia usługi (zalogowany klient, członek firmy lub system).
 *
 * @property int $id
 * @property int $request_id
 * @property int $shop_id
 * @property ServiceRequestMessageAuthor $author_role
 * @property int|null $author_id
 * @property string|null $body
 * @property Carbon|null $read_at
 * @property Carbon|null $pseudonymized_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read ServiceRequest $request
 * @property-read Shop $shop
 * @property-read User|null $author
 */
#[Table('service_request_messages')]
class ServiceRequestMessage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'request_id' => 'integer',
            'shop_id' => 'integer',
            'author_role' => ServiceRequestMessageAuthor::class,
            'author_id' => 'integer',
            'read_at' => 'datetime',
            'pseudonymized_at' => 'datetime',
        ];
    }

    public function bodyVisible(ServiceRequest $request): bool
    {
        return $this->pseudonymized_at === null && $this->body !== null && $request->contactVisible();
    }

    /** @return BelongsTo<ServiceRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'request_id');
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
