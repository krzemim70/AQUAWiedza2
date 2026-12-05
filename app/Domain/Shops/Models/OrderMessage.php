<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Wiadomość w wątku konkretnego zamówienia (klient, członek sklepu lub system).
 *
 * @property int $id
 * @property int $order_id
 * @property int $shop_id
 * @property OrderMessageAuthor $author_role
 * @property int|null $author_id
 * @property string|null $body
 * @property Carbon|null $read_at
 * @property Carbon|null $pseudonymized_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Order $order
 * @property-read Shop $shop
 * @property-read User|null $author
 */
#[Table('shop_order_messages')]
class OrderMessage extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'author_role' => OrderMessageAuthor::class,
            'read_at' => 'datetime',
            'pseudonymized_at' => 'datetime',
        ];
    }

    public function bodyVisible(Order $order): bool
    {
        return $this->pseudonymized_at === null && $this->body !== null && $order->contactVisible();
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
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
