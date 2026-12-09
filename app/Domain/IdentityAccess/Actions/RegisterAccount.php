<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Jobs\CheckShopApplicationInWhiteListJob;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\Consent;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\IdentityAccess\Nip;
use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\ShopTerms;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RegisterAccount
{
    public function __construct(
        private ?PanelAlerts $alerts = null,
        private ?ShopTerms $shopTerms = null,
    ) {}

    /** Zwraca null, gdy e-mail jest już zajęty (wołający nie ujawnia tego użytkownikowi). */
    public function handle(RegisterAccountData $data): ?User
    {
        if (User::where('email', $data->email)->exists()) {
            return null;
        }

        if ($data->type === AccountType::Shop && ! Nip::isValid((string) $data->nip)) {
            throw ValidationException::withMessages(['nip' => 'Sklep może prowadzić wyłącznie podmiot z poprawnym numerem NIP.']);
        }

        $profileType = ShopApplication::PROFILE_SHOP;
        if ($data->type === AccountType::Shop && $data->profileType !== null && trim($data->profileType) !== '') {
            $profileType = trim($data->profileType);
            if (! in_array($profileType, ShopApplication::PROFILES, true)) {
                throw ValidationException::withMessages(['profile_type' => 'Wybierz poprawny profil firmy.']);
            }
        }

        try {
            [$user, $application] = DB::transaction(function () use ($data, $profileType): array {
                $user = User::create([
                    'name' => $data->name, 'email' => $data->email, 'password' => $data->password, 'type' => $data->type,
                ]);
                $user->forceFill(['adult_declared_at' => now()])->save();

                $version = (string) app(Settings::class)->get(SettingKey::ConsentVersion);
                foreach (['terms' => true, 'privacy' => true, 'adult' => true, 'newsletter' => $data->newsletter] as $document => $granted) {
                    Consent::create([
                        'user_id' => $user->id, 'document' => $document, 'document_version' => $version,
                        'granted' => $granted, 'ip' => $data->ip, 'created_at' => now(),
                    ]);
                }

                $application = null;
                if ($data->type === AccountType::Shop) {
                    $shopTermsVersion = $data->shopTermsVersion ?? ($this->shopTerms ?? app(ShopTerms::class))->currentVersion();
                    $application = ShopApplication::create([
                        'user_id' => $user->id,
                        'company_name' => (string) $data->companyName,
                        'nip' => Nip::normalize((string) $data->nip),
                        'address' => (string) $data->address,
                        'phone' => (string) $data->phone,
                        'profile_type' => $profileType,
                        'prohibited_species_declared_at' => ($profileType !== ShopApplication::PROFILE_SERVICE_PROVIDER && $data->prohibitedSpeciesDeclared)
                            ? now()
                            : null,
                        'shop_terms_version' => $shopTermsVersion,
                    ]);

                    if ($shopTermsVersion !== null && $shopTermsVersion !== '') {
                        Consent::create([
                            'user_id' => $user->id,
                            'document' => 'shop_terms',
                            'document_version' => $shopTermsVersion,
                            'granted' => true,
                            'ip' => $data->ip,
                            'created_at' => now(),
                        ]);
                    }
                }

                if (! app(Settings::class)->get(SettingKey::EmailVerificationRequired)) {
                    app(ActivateAccount::class)->handle($user);
                    $user->refresh();
                }

                return [$user, $application];
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        DB::afterCommit(function () use ($user, $application): void {
            event(new Registered($user));

            if ($application !== null) {
                ($this->alerts ?? app(PanelAlerts::class))->shopApplicationSubmitted($application->id, $application->company_name);

                $whiteListUrl = config('services.mf_white_list.url', '');
                if (is_string($whiteListUrl) && trim($whiteListUrl) !== '') {
                    CheckShopApplicationInWhiteListJob::dispatch($application->id);
                }
            }
        });

        return $user;
    }
}
