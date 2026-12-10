<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopCompanyProfileData;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\ShopSlug;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Zapisuje dane siedziby, adres strony (slug), kontakt dla kupujących oraz oświadczenia właściciela sklepu. */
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
        $slug = $data->slug !== null ? ShopSlug::normalize($data->slug) : null;
        $returnPolicy = $data->returnPolicy !== null ? trim($data->returnPolicy) : null;
        if ($returnPolicy === '') {
            $returnPolicy = null;
        }

        if ($targetProfile !== $shop->profile_type && $targetProfile !== ShopProfile::Both) {
            throw ValidationException::withMessages([
                'profile_type' => 'Profil można rozszerzyć do „Sklep i usługodawca”. Aby ograniczyć profil, skontaktuj się z administratorem.',
            ]);
        }

        $requiresProhibitedSpecies = $targetProfile->requiresProhibitedSpeciesDeclaration();

        $input = [
            'address' => $address,
            'contact_email' => $contactEmail,
            'contact_phone' => $contactPhone,
            'declare_prohibited_species' => $data->declareProhibitedSpecies,
        ];
        $rules = [
            'address' => ['required', 'string', 'max:255'],
            'contact_email' => ['required', 'string', 'email', 'max:254'],
            'contact_phone' => ['required', 'string', 'regex:/^[0-9 +()-]{7,32}$/'],
            'declare_prohibited_species' => $requiresProhibitedSpecies ? ['accepted'] : ['boolean'],
        ];
        if ($slug !== null) {
            $input['slug'] = $slug;
            $rules['slug'] = [
                'required',
                'string',
                'min:2',
                'max:'.ShopSlug::MAX_LENGTH,
                'regex:'.ShopSlug::FORMAT_REGEX,
                'not_regex:'.ShopSlug::NON_NUMERIC_REGEX,
                Rule::unique('shops', 'slug')->ignore($shop->id),
            ];
        }
        if ($data->updateReturnPolicy) {
            $input['return_policy'] = $returnPolicy;
            $rules['return_policy'] = ['nullable', 'string', 'max:4000'];
        }

        Validator::make(
            $input,
            $rules,
            [
                'contact_phone.required' => 'Podaj numer telefonu kontaktowego.',
                'contact_phone.regex' => 'Podaj numer telefonu (cyfry, spacje, + i -).',
                'declare_prohibited_species.accepted' => 'Wymagane jest potwierdzenie oświadczenia o gatunkach zakazanych.',
                'slug.required' => 'Podaj adres strony sklepu (slug).',
                'slug.min' => 'Adres strony sklepu (slug) musi mieć co najmniej 2 znaki.',
                'slug.max' => 'Adres strony sklepu (slug) może mieć maksymalnie 120 znaków.',
                'slug.regex' => 'Adres strony sklepu (slug) może zawierać wyłącznie małe litery a-z, cyfry i myślniki (bez myślnika na początku ani końcu).',
                'slug.not_regex' => 'Adres strony sklepu (slug) nie może składać się wyłącznie z cyfr.',
                'slug.unique' => 'Ten adres strony sklepu jest już zajęty.',
            ],
            [
                'address' => 'adres siedziby',
                'contact_email' => 'e-mail kontaktowy',
                'contact_phone' => 'telefon kontaktowy',
                'slug' => 'adres strony sklepu (slug)',
                'return_policy' => 'zasady zwrotów',
            ],
        )->validate();

        return DB::transaction(function () use ($actor, $shop, $address, $contactEmail, $contactPhone, $data, $targetProfile, $requiresProhibitedSpecies, $slug, $returnPolicy): Shop {
            $shop = Shop::lockForUpdate()->findOrFail($shop->id);
            $currentTerms = $data->acceptShopTerms ? ShopTermsVersion::currentAt() : null;

            $updates = [
                'address' => $address,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'profile_type' => $targetProfile,
            ];

            if ($slug !== null) {
                $updates['slug'] = $slug;
            }

            if ($data->updateReturnPolicy) {
                $updates['return_policy'] = $returnPolicy;
            }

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
                    'slug' => $shop->slug,
                    'has_return_policy' => filled($shop->return_policy),
                ])
                ->log('shop company profile updated');

            return $shop;
        });
    }
}
