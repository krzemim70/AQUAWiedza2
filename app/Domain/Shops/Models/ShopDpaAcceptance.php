<?php

namespace App\Domain\Shops\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Dowód akceptacji wersji umowy powierzenia przetwarzania danych (art. 28 RODO) przez sklep.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $version
 * @property int|null $accepted_by
 * @property Carbon $accepted_at
 * @property-read Shop $shop
 * @property-read User|null $acceptedBy
 */
#[Table('shop_dpa_acceptances')]
#[Fillable(['shop_id', 'version', 'accepted_by', 'accepted_at'])]
class ShopDpaAcceptance extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime:Y-m-d H:i:s.u',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return BelongsTo<User, $this> */
    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }
}
