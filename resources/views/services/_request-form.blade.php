@php
    $user = auth()->user();
    $guestAllowed = (bool) ($guestEnabled ?? true);
    $ownShop = (bool) ($isOwnShop ?? false);
    $requestOfferId = $offerId ?? $offer->id;
    $requestShopName = $shopName ?? $offer->shop->name;
@endphp

@if ($ownShop)
    <x-alert type="info">
        Ta oferta usługi należy do Twojej firmy. Nie możesz wysłać zgłoszenia do własnej firmy.
    </x-alert>
@elseif ($user === null && ! $guestAllowed)
    <x-alert type="info">
        Zgłaszanie usług przez gości jest obecnie wyłączone. Zaloguj się, aby wysłać zgłoszenie.
    </x-alert>
    <p class="mt-4">
        <x-button :href="route('login')">Zaloguj się</x-button>
    </p>
@else
    @if ($errors->has('form') || $errors->has('service_offer_id'))
        <x-alert type="error" class="mb-4">
            {{ $errors->first('form') ?: $errors->first('service_offer_id') }}
        </x-alert>
    @endif

    <form method="POST" action="{{ route('services.request.store', $requestOfferId) }}" class="space-y-4">
        @csrf
        <input type="hidden" name="form_token" value="{{ $formToken }}">
        <div class="sr-only" aria-hidden="true">
            <label for="service-request-fax">Nie wypełniaj tego pola</label>
            <input id="service-request-fax" type="text" name="fax" tabindex="-1" autocomplete="off">
        </div>

        <div class="field">
            <label for="service-request-name">Imię i nazwisko lub nazwa</label>
            <input
                id="service-request-name"
                type="text"
                name="contact_name"
                value="{{ old('contact_name', $user?->name) }}"
                maxlength="160"
                required
                autocomplete="name"
                @error('contact_name') aria-invalid="true" aria-describedby="service-request-name-error" @enderror
            >
            @error('contact_name')
                <p id="service-request-name-error" class="field-error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field">
                <label for="service-request-email">Adres e-mail</label>
                <input
                    id="service-request-email"
                    type="email"
                    name="contact_email"
                    value="{{ old('contact_email', $user?->email) }}"
                    maxlength="254"
                    autocomplete="email"
                    aria-describedby="service-request-contact-hint{{ $errors->has('contact_email') ? ' service-request-email-error' : '' }}"
                    @error('contact_email') aria-invalid="true" @enderror
                >
                @error('contact_email')
                    <p id="service-request-email-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="field">
                <label for="service-request-phone">Telefon</label>
                <input
                    id="service-request-phone"
                    type="tel"
                    name="contact_phone"
                    value="{{ old('contact_phone') }}"
                    maxlength="32"
                    autocomplete="tel"
                    aria-describedby="service-request-contact-hint{{ $errors->has('contact_phone') ? ' service-request-phone-error' : '' }}"
                    @error('contact_phone') aria-invalid="true" @enderror
                >
                @error('contact_phone')
                    <p id="service-request-phone-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </div>
        <p id="service-request-contact-hint" class="mt-0 text-sm text-muted">
            Podaj co najmniej jedną formę kontaktu: adres e-mail albo numer telefonu.
        </p>

        <div class="grid gap-4 sm:grid-cols-2">
            <div class="field">
                <label for="service-request-city">Miejscowość realizacji</label>
                <input
                    id="service-request-city"
                    type="text"
                    name="city"
                    value="{{ old('city', $user?->city) }}"
                    maxlength="120"
                    required
                    autocomplete="address-level2"
                    @error('city') aria-invalid="true" aria-describedby="service-request-city-error" @enderror
                >
                @error('city')
                    <p id="service-request-city-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="field">
                <label for="service-request-address">Adres (opcjonalnie)</label>
                <input
                    id="service-request-address"
                    type="text"
                    name="contact_address"
                    value="{{ old('contact_address') }}"
                    maxlength="255"
                    autocomplete="street-address"
                    @error('contact_address') aria-invalid="true" aria-describedby="service-request-address-error" @enderror
                >
                @error('contact_address')
                    <p id="service-request-address-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <div class="field">
                <label for="service-request-date">Preferowana data (opcjonalnie)</label>
                <input
                    id="service-request-date"
                    type="date"
                    name="preferred_date"
                    value="{{ old('preferred_date') }}"
                    min="{{ now(config('app.display_timezone'))->toDateString() }}"
                    @error('preferred_date') aria-invalid="true" aria-describedby="service-request-date-error" @enderror
                >
                @error('preferred_date')
                    <p id="service-request-date-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="field">
                <label for="service-request-time">Preferowana pora (opcjonalnie)</label>
                <input
                    id="service-request-time"
                    type="text"
                    name="preferred_time_note"
                    value="{{ old('preferred_time_note') }}"
                    maxlength="120"
                    placeholder="np. po 16:00"
                    @error('preferred_time_note') aria-invalid="true" aria-describedby="service-request-time-error" @enderror
                >
                @error('preferred_time_note')
                    <p id="service-request-time-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <div class="field">
                <label for="service-request-volume">Pojemność akwarium w litrach (opcjonalnie)</label>
                <input
                    id="service-request-volume"
                    type="number"
                    name="tank_volume_l"
                    value="{{ old('tank_volume_l') }}"
                    min="1"
                    max="100000"
                    inputmode="numeric"
                    @error('tank_volume_l') aria-invalid="true" aria-describedby="service-request-volume-error" @enderror
                >
                @error('tank_volume_l')
                    <p id="service-request-volume-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="field">
            <label for="service-request-description">Opis zlecenia (opcjonalnie)</label>
            <textarea
                id="service-request-description"
                name="description"
                rows="4"
                maxlength="3000"
                @error('description') aria-invalid="true" aria-describedby="service-request-description-error" @enderror
            >{{ old('description') }}</textarea>
            @error('description')
                <p id="service-request-description-error" class="field-error" role="alert">{{ $message }}</p>
            @enderror
        </div>

        @guest
            <div class="field">
                <div class="flex flex-wrap items-start gap-x-2">
                    <label for="service-request-consent" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-2 py-2">
                        <input
                            id="service-request-consent"
                            type="checkbox"
                            name="data_consent"
                            value="1"
                            class="mt-1 shrink-0"
                            @checked(old('data_consent'))
                            required
                            @error('data_consent') aria-invalid="true" aria-describedby="service-request-consent-error" @enderror
                        >
                        <span>Wyrażam zgodę na przetwarzanie moich danych kontaktowych i treści zgłoszenia w celu jego przekazania firmie {{ $requestShopName }} oraz obsługi zapytania o usługę.</span>
                    </label>
                    <a href="{{ route('page', 'prywatnosc') }}" class="inline-flex min-h-11 items-center underline">Polityka prywatności</a>
                </div>
                @error('data_consent')
                    <p id="service-request-consent-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
        @endguest

        <p class="pt-2">
            <x-button type="submit">Zamów usługę</x-button>
        </p>
    </form>
@endif
