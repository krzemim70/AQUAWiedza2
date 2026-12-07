@extends('layouts.public')

@section('title', 'Rejestracja | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>{{ $shop ? 'Rejestracja sklepu lub usługodawcy' : 'Rejestracja akwarysty' }}</h1>
    @include('auth._messages')
    <form method="POST" action="{{ route('register.create', $type) }}">
        @csrf
        <input type="hidden" name="form_token" value="{{ $formToken }}">
        <div class="sr-only" aria-hidden="true">
            <label for="register-fax">Nie wypełniaj tego pola</label>
            <input id="register-fax" type="text" name="fax" tabindex="-1" autocomplete="off">
        </div>
        <div class="field">
            <label for="register-name">Imię i nazwisko</label>
            <input id="register-name" type="text" name="name" value="{{ old('name') }}" required autocomplete="name" @error('name') aria-invalid="true" aria-describedby="register-name-error" @enderror>
            @error('name')<p id="register-name-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="register-email">E-mail</label>
            <input id="register-email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email" @error('email') aria-invalid="true" aria-describedby="register-email-error" @enderror>
            @error('email')<p id="register-email-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="register-password">Hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="register-password" class="!mt-0 flex-1" type="password" name="password" required autocomplete="new-password" @error('password') aria-invalid="true" aria-describedby="register-password-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="register-password" aria-pressed="false" aria-controls="register-password">Pokaż hasło</x-button>
            </div>
            @error('password')<p id="register-password-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="register-password-confirmation">Powtórz hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="register-password-confirmation" class="!mt-0 flex-1" type="password" name="password_confirmation" required autocomplete="new-password" @error('password_confirmation') aria-invalid="true" aria-describedby="register-password-confirmation-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="register-password-confirmation" aria-pressed="false" aria-controls="register-password-confirmation">Pokaż hasło</x-button>
            </div>
            @error('password_confirmation')<p id="register-password-confirmation-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        @if ($shop)
            @php($selectedProfile = old('profile_type', 'shop'))
            <fieldset class="field">
                <legend class="mb-2 block text-sm font-medium">Profil działalności</legend>
                <div class="space-y-2">
                    <label for="register-profile-shop" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                        <input id="register-profile-shop" type="radio" name="profile_type" value="shop" class="shrink-0" @checked($selectedProfile === 'shop')>
                        <span>Sklep (sprzedaż produktów)</span>
                    </label>
                    <label for="register-profile-service" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                        <input id="register-profile-service" type="radio" name="profile_type" value="service_provider" class="shrink-0" @checked($selectedProfile === 'service_provider')>
                        <span>Usługodawca (oferty usług akwarystycznych)</span>
                    </label>
                    <label for="register-profile-both" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                        <input id="register-profile-both" type="radio" name="profile_type" value="both" class="shrink-0" @checked($selectedProfile === 'both')>
                        <span>Sklep i usługodawca (produkty oraz usługi)</span>
                    </label>
                </div>
                @error('profile_type')<p id="register-profile-type-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </fieldset>
            <div class="field">
                <label for="register-company-name">Nazwa firmy</label>
                <input id="register-company-name" type="text" name="company_name" value="{{ old('company_name') }}" required autocomplete="organization" @error('company_name') aria-invalid="true" aria-describedby="register-company-name-error" @enderror>
                @error('company_name')<p id="register-company-name-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="register-nip">NIP</label>
                <input id="register-nip" type="text" name="nip" value="{{ old('nip') }}" required inputmode="numeric" autocomplete="off" @error('nip') aria-invalid="true" aria-describedby="register-nip-error" @enderror>
                @error('nip')<p id="register-nip-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="register-address">Adres</label>
                <input id="register-address" type="text" name="address" value="{{ old('address') }}" required autocomplete="street-address" @error('address') aria-invalid="true" aria-describedby="register-address-error" @enderror>
                @error('address')<p id="register-address-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <label for="register-phone">Telefon</label>
                <input id="register-phone" type="tel" name="phone" value="{{ old('phone') }}" required autocomplete="tel" @error('phone') aria-invalid="true" aria-describedby="register-phone-error" @enderror>
                @error('phone')<p id="register-phone-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
        <div class="field">
            <div class="flex flex-wrap items-center gap-x-2 [&_a]:inline-flex [&_a]:min-h-11 [&_a]:items-center [&_a]:underline">
                <label for="register-terms" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                    <input id="register-terms" type="checkbox" name="terms" value="1" class="shrink-0" @checked(old('terms')) required @error('terms') aria-invalid="true" aria-describedby="register-terms-error" @enderror>
                    <span>Akceptuję regulamin</span>
                </label>
                <a href="{{ route('page', 'regulamin') }}">Przeczytaj regulamin</a>
            </div>
            @error('terms')<p id="register-terms-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <div class="flex flex-wrap items-center gap-x-2 [&_a]:inline-flex [&_a]:min-h-11 [&_a]:items-center [&_a]:underline">
                <label for="register-privacy" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                    <input id="register-privacy" type="checkbox" name="privacy" value="1" class="shrink-0" @checked(old('privacy')) required @error('privacy') aria-invalid="true" aria-describedby="register-privacy-error" @enderror>
                    <span>Zapoznałem(-am) się z polityką prywatności</span>
                </label>
                <a href="{{ route('page', 'prywatnosc') }}">Przeczytaj politykę prywatności</a>
            </div>
            @error('privacy')<p id="register-privacy-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="register-adult" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                <input id="register-adult" type="checkbox" name="adult" value="1" class="shrink-0" @checked(old('adult')) required @error('adult') aria-invalid="true" aria-describedby="register-adult-error" @enderror>
                <span>Oświadczam, że jestem pełnoletni(-a)</span>
            </label>
            @error('adult')<p id="register-adult-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        @if ($shop)
            <div class="field" data-prohibited-species-field @if ($selectedProfile === 'service_provider') hidden @endif>
                <label for="register-prohibited-species" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-2 py-2">
                    <input id="register-prohibited-species" type="checkbox" name="prohibited_species" value="1" class="mt-1 shrink-0" @checked(old('prohibited_species')) @error('prohibited_species') aria-invalid="true" aria-describedby="register-prohibited-species-error" @enderror>
                    <span>Oświadczam, że prowadzę działalność gospodarczą pod podanym numerem NIP i zobowiązuję się nie wystawiać w serwisie gatunków zakazanych (w tym inwazyjnych gatunków obcych IGO oraz gatunków chronionych bez wymaganych zezwoleń). Wymagane dla profilu Sklep oraz Sklep i usługodawca.</span>
                </label>
                @error('prohibited_species')<p id="register-prohibited-species-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="field">
                <div class="flex flex-wrap items-center gap-x-2">
                    <label for="register-shop-terms" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                        <input id="register-shop-terms" type="checkbox" name="shop_terms" value="1" class="shrink-0" @checked(old('shop_terms')) required @error('shop_terms') aria-invalid="true" aria-describedby="register-shop-terms-error" @enderror>
                        <span>Akceptuję Regulamin dla Sklepów</span>
                    </label>
                    <a href="{{ route('shops.terms.show') }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center underline">Przeczytaj Regulamin dla Sklepów</a>
                </div>
                @error('shop_terms')<p id="register-shop-terms-error" class="field-error" role="alert">{{ $message }}</p>@enderror
            </div>
        @endif
        <div class="field">
            <label for="register-newsletter" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-2 py-2">
                <input id="register-newsletter" type="checkbox" name="newsletter" value="1" class="mt-1 shrink-0" @checked(old('newsletter'))>
                <span>Chcę otrzymywać informacje e-mail (opcjonalnie, można wycofać w każdej chwili)</span>
            </label>
        </div>
        <p><x-button type="submit">Załóż konto</x-button></p>
    </form>
</div>
@endsection
