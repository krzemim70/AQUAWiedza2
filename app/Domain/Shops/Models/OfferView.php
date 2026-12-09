<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Dzienne anonimowe zliczenie wyświetleń pojedynczej oferty sklepu (bez danych osobowych).
 *
 * @property int $offer_id
 * @property Carbon $view_date
 * @property int $views
 * @property-read Offer $offer
 */
#[Table('shop_offer_views')]
class OfferView extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'offer_id' => 'integer',
            'view_date' => 'date',
            'views' => 'integer',
        ];
    }

    /** @return BelongsTo<Offer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class, 'offer_id');
    }
}
