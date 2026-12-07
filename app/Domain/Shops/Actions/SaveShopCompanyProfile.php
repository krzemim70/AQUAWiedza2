<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Zapisuje dane siedziby, kontakt dla kupujących oraz oświadczenia właściciela sklepu. */
class SaveShopCompanyProfile
{
    public function __construct(private Access $access) {}

    public function handle(User $actor, Shop $shop, ShopCompanyProfileData $data): Shop
    {
        $this->access->authorizeOwner($actor, $shop->id);

        $address = trim($data->address);
        $contactEmail = trim($data->contactEmail);
        $contactPhone = trim($data->contactPhone);
        $targetProfile = $data->profileType ?? $shop->profile_type;

        if ($targetProfile !== $shop->profile_type && $targetProfile !== ShopProfile::Both) {
            throw ValidationException::withMessages([
                'profile_type' => 'Profil można rozszerzyć do „Sklep i usługodawca”. Aby ograniczyć profil, skontaktuj się z administratorem.',
            ]);
        }

        $requiresProhibitedSpecies = $targetProfile->requiresProhibitedSpeciesDeclaration();

        Validator::make(
            [
                'address' => $address,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'declare_prohibited_species' => $data->declareProhibitedSpecies,
            ],
            [
                'address' => ['required', 'string', 'max:255'],
                'contact_email' => ['required', 'string', 'email', 'max:254'],
                'contact_phone' => ['required', 'string', 'regex:/^[0-9 +()-]{7,32}$/'],
                'declare_prohibited_species' => $requiresProhibitedSpecies ? ['accepted'] : ['boolean'],
            ],
            [
                'contact_phone.required' => 'Podaj numer telefonu kontaktowego.',
                'contact_phone.regex' => 'Podaj numer telefonu (cyfry, spacje, + i -).',
                'declare_prohibited_species.accepted' => 'Wymagane jest potwierdzenie oświadczenia o gatunkach zakazanych.',
            ],
            [
                'address' => 'adres siedziby',
                'contact_email' => 'e-mail kontaktowy',
                'contact_phone' => 'telefon kontaktowy',
            ],
        )->validate();

        return DB::transaction(function () use ($actor, $shop, $address, $contactEmail, $contactPhone, $data, $targetProfile, $requiresProhibitedSpecies): Shop {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $currentTerms = $data->acceptShopTerms ? ShopTermsVersion::currentAt() : null;

            $updates = [
                'address' => $address,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'profile_type' => $targetProfile,
            ];

            if ($requiresProhibitedSpecies && $shop->prohibited_species_declared_at === null) {
                $updates['prohibited_species_declared_at'] = now();
            }

            if ($currentTerms !== null && ($shop->shop_terms_version !== $currentTerms->version || $shop->shop_terms_accepted_at === null)) {
                $updates['shop_terms_version'] = $currentTerms->version;
                $updates['shop_terms_accepted_at'] = now();
            }

            $shop->forceFill($updates)->save();

            activity()
                ->performedOn($shop)
                ->causedBy($actor)
                ->withProperties([
                    'shop_terms_version' => $shop->shop_terms_version,
                    'profile_type' => $shop->profile_type->value,
                ])
                ->log('shop company profile updated');

            return $shop;
        });
    }
}
