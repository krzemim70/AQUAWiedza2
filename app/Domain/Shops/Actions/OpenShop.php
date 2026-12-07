<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Nip;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\ShopSlug;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Otwiera sklep po pozytywnej weryfikacji firmy: stan „w przygotowaniu” i właściciel. Jeden sklep na NIP. */
class OpenShop
{
    public function handle(
        User $owner,
        string $name,
        string $nip,
        ?string $address = null,
        ?string $contactPhone = null,
        ?string $contactEmail = null,
        ?CarbonInterface $prohibitedSpeciesDeclaredAt = null,
        ?string $shopTermsVersion = null,
        ShopProfile $profileType = ShopProfile::Shop,
    ): Shop {
        $nip = Nip::normalize($nip);
        if (! Nip::isValid($nip)) {
            throw ValidationException::withMessages(['nip' => 'Sklep może prowadzić wyłącznie podmiot z poprawnym numerem NIP.']);
        }

        $resolvedAddress = self::trimmedOrNull($address);
        $resolvedPhone = self::trimmedOrNull($contactPhone);
        $resolvedEmail = self::trimmedOrNull($contactEmail) ?? $owner->email;
        $resolvedTermsVersion = self::trimmedOrNull($shopTermsVersion);

        return DB::transaction(function () use (
            $owner,
            $name,
            $nip,
            $resolvedAddress,
            $resolvedPhone,
            $resolvedEmail,
            $prohibitedSpeciesDeclaredAt,
            $resolvedTermsVersion,
            $profileType,
        ) {
            if (Shop::where('nip', $nip)->exists()) {
                throw ValidationException::withMessages(['nip' => 'Sklep z tym numerem NIP już istnieje.']);
            }

            $shop = Shop::create([
                'name' => $name,
                'slug' => ShopSlug::uniqueForName($name),
                'nip' => $nip,
                'address' => $resolvedAddress,
                'contact_email' => $resolvedEmail,
                'contact_phone' => $resolvedPhone,
                'prohibited_species_declared_at' => $profileType->requiresProhibitedSpeciesDeclaration()
                    ? $prohibitedSpeciesDeclaredAt
                    : null,
                'shop_terms_version' => $resolvedTermsVersion,
                'shop_terms_accepted_at' => $resolvedTermsVersion !== null ? now() : null,
                'state' => ShopState::Preparation,
                'profile_type' => $profileType,
            ]);
            Member::create(['shop_id' => $shop->id, 'user_id' => $owner->id, 'role' => MemberRole::Owner]);
            activity()->performedOn($shop)->causedBy($owner)->log('shop opened');

            return $shop;
        });
    }

    private static function trimmedOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
