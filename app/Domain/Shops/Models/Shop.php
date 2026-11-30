<?php

namespace App\Domain\Shops\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $nip
 * @property string|null $address
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property Carbon|null $prohibited_species_declared_at
 * @property string|null $shop_terms_version
 * @property Carbon|null $shop_terms_accepted_at
 * @property ShopState $state
 * @property Carbon|null $activated_at
 */
#[Fillable([
    'name',
    'slug',
    'nip',
    'address',
    'contact_email',
    'contact_phone',
    'prohibited_species_declared_at',
    'shop_terms_version',
    'shop_terms_accepted_at',
    'state',
])]
class Shop extends Model
{
    protected function casts(): array
    {
        return [
            'state' => ShopState::class,
            'activated_at' => 'datetime',
            'prohibited_species_declared_at' => 'datetime',
            'shop_terms_accepted_at' => 'datetime',
        ];
    }

    /** @return HasMany<Location, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /** @return HasMany<Member, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }

    /** @return HasMany<Offer, $this> */
    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    /** @return HasMany<Review, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /** @return HasMany<ActivationException, $this> */
    public function activationExceptions(): HasMany
    {
        return $this->hasMany(ActivationException::class);
    }
}
