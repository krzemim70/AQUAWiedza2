<?php

namespace App\Http\Controllers\Auth;

use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\IdentityAccess\Nip;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\ShopTerms;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class RegisterController
{
    private const TYPES = ['akwarysta' => AccountType::Aquarist, 'sklep' => AccountType::Shop];

    public function choose(): View
    {
        return view('auth.register-choose');
    }

    public function create(string $type): View
    {
        return view('auth.register', [
            'type' => $type,
            'shop' => $type === 'sklep',
            'formToken' => Crypt::encryptString((string) now()->timestamp),
        ]);
    }

    public function store(Request $request, string $type, Settings $settings, RegisterAccount $register, ShopTerms $shopTerms): RedirectResponse
    {
        $accountType = self::TYPES[$type];
        $shop = $accountType === AccountType::Shop;

        // Limit na IP poprzedza kontrolę antybotową i walidację danych.
        $rate = $settings->get(SettingKey::RegistrationRate);
        $key = 'register:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, $rate['max'])) {
            abort(429, headers: ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, $rate['window_seconds']);

        $timer = $settings->get(SettingKey::RegistrationTimer);
        if ($request->filled('fax') || ! $this->filledInTime($request, $timer['min'], $timer['max'])) {
            return back()->withInput($request->only('name', 'email', 'company_name', 'nip', 'address', 'phone', 'profile_type'))
                ->withErrors(['form' => 'Nie udało się wysłać formularza. Spróbuj ponownie za chwilę.']);
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'confirmed', Password::min((int) $settings->get(SettingKey::PasswordMinLength))],
            'terms' => ['accepted'],
            'privacy' => ['accepted'],
            'adult' => ['accepted'],
            'newsletter' => ['boolean'],
        ];
        $requiresProhibitedSpecies = false;
        if ($shop) {
            $rawProfile = (string) $request->input('profile_type', ShopApplication::PROFILE_SHOP);
            $requiresProhibitedSpecies = $rawProfile !== ShopApplication::PROFILE_SERVICE_PROVIDER;
            $rules += [
                'profile_type' => ['sometimes', 'required', Rule::in(ShopApplication::PROFILES)],
                'company_name' => ['required', 'string', 'max:255'],
                'nip' => ['required', fn ($a, $v, $fail) => Nip::isValid((string) $v) || $fail('Niepoprawny NIP.')],
                'address' => ['required', 'string', 'max:255'],
                'phone' => ['required', 'string', 'max:32'],
                'prohibited_species' => $requiresProhibitedSpecies ? ['accepted'] : ['nullable', 'boolean'],
                'shop_terms' => ['accepted'],
            ];
        }
        $v = $request->validate($rules);

        $profileType = $shop ? (string) ($v['profile_type'] ?? ShopApplication::PROFILE_SHOP) : null;

        $user = $register->handle(new RegisterAccountData(
            $accountType,
            $v['name'],
            $v['email'],
            $v['password'],
            $request->boolean('newsletter'),
            $request->ip(),
            $v['company_name'] ?? null,
            $v['nip'] ?? null,
            $v['address'] ?? null,
            $v['phone'] ?? null,
            prohibitedSpeciesDeclared: $shop && $requiresProhibitedSpecies && $request->boolean('prohibited_species'),
            shopTermsVersion: $shop ? $shopTerms->currentVersion() : null,
            profileType: $profileType,
        ));

        if ($user?->hasVerifiedEmail()) {
            Auth::login($user);
            $request->session()->regenerate();

            return redirect()->intended($user->homePath());
        }

        // ta sama odpowiedź także dla zajętego adresu (brak enumeracji kont)
        return redirect()->route('register.done');
    }

    public function done(): View
    {
        return view('auth.registered');
    }

    private function filledInTime(Request $request, int $min, int $max): bool
    {
        try {
            $age = now()->timestamp - (int) Crypt::decryptString((string) $request->input('form_token'));
        } catch (DecryptException) {
            return false;
        }

        return $age >= $min && $age <= $max;
    }
}
