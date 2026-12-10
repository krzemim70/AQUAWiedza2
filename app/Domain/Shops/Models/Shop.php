<?php

namespace App\Domain\Shops\Models;

use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\ShopSlug;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $nip
 * @property string|null $address
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string|null $return_policy
 * @property Carbon|null $prohibited_species_declared_at
 * @property string|null $shop_terms_version
 * @property Carbon|null $shop_terms_accepted_at
 * @property ShopState $state
 * @property ShopProfile $profile_type
 * @property Carbon|null $activated_at
 * @property string|null $billing_plan
 * @property Carbon|null $plan_ends_at
 * @property Carbon|null $in_stock_suspended_at
 * @property string|null $in_stock_suspension_reason
 * @property Carbon|null $in_stock_restored_at
 * @property bool $allows_at_pickup
 * @property string|null $online_timing_override
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'slug',
    'nip',
    'address',
    'contact_email',
    'contact_phone',
    'return_policy',
    'prohibited_species_declared_at',
    'shop_terms_version',
    'shop_terms_accepted_at',
    'state',
    'profile_type',
])]
class Shop extends Model
{
    public const DEFAULT_RETURN_POLICY = "Konsument może odstąpić od umowy zawartej na odległość w terminie 14 dni od otrzymania towaru (sprzęt, pokarmy, preparaty, dekoracje). Zwrot towaru odbywa się na koszt kupującego po wcześniejszym kontakcie ze sklepem.\n\nZwierzęta żywe (ryby, krewetki, ślimaki) oraz rośliny żywe nie podlegają zwrotowi w ramach odstąpienia od umowy (art. 38 pkt 4 ustawy o prawach konsumenta), co nie wyłącza odpowiedzialności sklepu za zgodność towaru z umową i reklamacji.";

    /** @use HasApiTokens<PersonalAccessToken> */
    use HasApiTokens;

    protected $attributes = [
        'allows_at_pickup' => true,
        'profile_type' => 'shop',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $shop): void {
            $rawSlug = $shop->getAttributes()['slug'] ?? null;
            if (! is_string($rawSlug) || trim($rawSlug) === '') {
                $shop->slug = ShopSlug::uniqueForName((string) ($shop->getAttributes()['name'] ?? ''));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'state' => ShopState::class,
            'profile_type' => ShopProfile::class,
            'activated_at' => 'datetime',
            'prohibited_species_declared_at' => 'datetime',
            'shop_terms_accepted_at' => 'datetime',
            'plan_ends_at' => 'datetime:Y-m-d H:i:s.u',
            'in_stock_suspended_at' => 'datetime:Y-m-d H:i:s.u',
            'in_stock_restored_at' => 'datetime:Y-m-d H:i:s.u',
            'allows_at_pickup' => 'boolean',
        ];
    }

    public function supportsProducts(): bool
    {
        return $this->profile_type->supportsProducts();
    }

    public function supportsServices(): bool
    {
        return $this->profile_type->supportsServices();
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

    /** @return HasMany<StockItem, $this> */
    public function stockItems(): HasMany
    {
        return $this->hasMany(StockItem::class);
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

    /** @return HasMany<ShopDpaAcceptance, $this> */
    public function dpaAcceptances(): HasMany
    {
        return $this->hasMany(ShopDpaAcceptance::class)->latest('accepted_at');
    }

    /** @return HasMany<Supplier, $this> */
    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    /** @return HasMany<Delivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class)->latest('received_at');
    }

    /** @return HasMany<StockBatch, $this> */
    public function stockBatches(): HasMany
    {
        return $this->hasMany(StockBatch::class);
    }

    /** @return HasMany<StockLoss, $this> */
    public function stockLosses(): HasMany
    {
        return $this->hasMany(StockLoss::class)->latest('occurred_at');
    }

    /** @return HasMany<MerchantAccount, $this> */
    public function merchantAccounts(): HasMany
    {
        return $this->hasMany(MerchantAccount::class);
    }

    /** @return HasMany<Order, $this> */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /** @return HasMany<CounterSale, $this> */
    public function counterSales(): HasMany
    {
        return $this->hasMany(CounterSale::class)->latest('sold_at');
    }

    /** @return HasMany<CashflowEntry, $this> */
    public function cashflowEntries(): HasMany
    {
        return $this->hasMany(CashflowEntry::class)->latest('occurred_on')->latest('id');
    }

    /** @return HasMany<Stocktake, $this> */
    public function stocktakes(): HasMany
    {
        return $this->hasMany(Stocktake::class)->latest('stocktake_date')->latest('id');
    }

    /** @return HasOne<ShopWebhookEndpoint, $this> */
    public function webhookEndpoint(): HasOne
    {
        return $this->hasOne(ShopWebhookEndpoint::class);
    }

    /** @return HasMany<ShopWebhookDelivery, $this> */
    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(ShopWebhookDelivery::class)->latest('id');
    }

    /** @return HasMany<ShopArchiveExport, $this> */
    public function archiveExports(): HasMany
    {
        return $this->hasMany(ShopArchiveExport::class)->latest('id');
    }

    /** @return HasMany<ServiceOffer, $this> */
    public function serviceOffers(): HasMany
    {
        return $this->hasMany(ServiceOffer::class);
    }

    /** @return HasMany<ServiceRequest, $this> */
    public function serviceRequests(): HasMany
    {
        return $this->hasMany(ServiceRequest::class);
    }
}
