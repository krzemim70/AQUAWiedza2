<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Migawka kontaktu klienta widoczna dla sklepu (nick, e-mail, telefon oraz opcjonalny adres dostawy przy dowozie).
 *
 * @property int $order_id
 * @property string $nick
 * @property string $email
 * @property string $phone
 * @property int|null $delivery_locality_id
 * @property string|null $delivery_street
 * @property string|null $delivery_postal_code
 * @property string|null $delivery_locality_name
 * @property string|null $delivery_commune
 * @property string|null $delivery_voivodeship
 * @property float|null $delivery_distance_km
 * @property string|null $shipping_recipient_name
 * @property string|null $shipping_street
 * @property string|null $shipping_postal_code
 * @property string|null $shipping_city
 * @property string|null $shipping_phone
 */
#[Table('shop_order_contacts')]
class OrderContact extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'order_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'delivery_locality_id' => 'integer',
            'delivery_distance_km' => 'float',
        ];
    }

    /** @return BelongsTo<DeliveryLocality, $this> */
    public function deliveryLocality(): BelongsTo
    {
        return $this->belongsTo(DeliveryLocality::class, 'delivery_locality_id');
    }

    public function formattedDeliveryAddress(): ?string
    {
        $street = trim((string) ($this->delivery_street ?? ''));
        $postal = trim((string) ($this->delivery_postal_code ?? ''));
        $locality = trim((string) ($this->delivery_locality_name ?? ''));

        if ($street === '' && $locality === '') {
            return null;
        }

        $cityPart = trim("{$postal} {$locality}");
        $parts = array_filter([$street, $cityPart], static fn (string $v): bool => $v !== '');

        return implode(', ', $parts);
    }

    public function formattedShippingAddress(): ?string
    {
        $street = trim((string) ($this->shipping_street ?? ''));
        $postal = trim((string) ($this->shipping_postal_code ?? ''));
        $city = trim((string) ($this->shipping_city ?? ''));

        if ($street === '' && $city === '') {
            return null;
        }

        $cityPart = trim("{$postal} {$city}");
        $parts = array_filter([$street, $cityPart], static fn (string $v): bool => $v !== '');

        return implode(', ', $parts);
    }
}
