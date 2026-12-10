@props([
    'city' => null,
    'alreadyRequested' => false,
])

@php
    $trimmedCity = is_string($city) ? trim($city) : '';
    $statusMessage = session('city_alert_status');
    $errorMessage = $errors->getBag('cityAlert')->first('city');
@endphp

<div class="city-alert-box" data-city-shop-alert>
    @if (is_string($statusMessage) && $statusMessage !== '')
        <x-alert type="success" class="mb-3">{{ $statusMessage }}</x-alert>
    @endif

    @if (session('notification_consent_status'))
        <x-alert type="success" class="mb-3">{{ session('notification_consent_status') }}</x-alert>
    @endif

    @if (session('ask_notification_consent') === 'city_shops')
        <div class="mb-3">
            <x-notification-consent-card topic="city_shops" />
        </div>
    @endif

    @if ($errorMessage !== '')
        <x-alert type="error" class="mb-3">{{ $errorMessage }}</x-alert>
    @endif

    @guest
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="!mb-0 text-sm text-text-2">
                Chcesz dostać e-mail, gdy w Twoim mieście pojawi się sklep?
            </p>
            <x-button variant="secondary" :href="route('register')" class="min-h-11">
                Załóż konto, żeby dostać powiadomienie
            </x-button>
        </div>
    @else
        @if ($alreadyRequested && $trimmedCity !== '')
            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="!mb-0 text-sm text-text-2">
                    Powiadomimy Cię e-mailem, gdy w mieście <strong>{{ $trimmedCity }}</strong> pojawi się aktywna placówka sklepu.
                </p>
                <a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-aqua-700 underline">
                    Zarządzaj w Moim koncie
                </a>
            </div>
        @else
            <form method="POST" action="{{ route('city-alerts.store') }}" class="flex flex-wrap items-end gap-3">
                @csrf
                @if ($trimmedCity !== '')
                    <input type="hidden" name="city" value="{{ $trimmedCity }}">
                @else
                    <div class="min-w-48 flex-1">
                        <label for="city-alert-input">Twoje miasto</label>
                        <input
                            id="city-alert-input"
                            type="text"
                            name="city"
                            value="{{ old('city') }}"
                            required
                            maxlength="100"
                            placeholder="np. Białystok"
                            autocomplete="address-level2"
                            class="min-h-11"
                        >
                    </div>
                @endif
                <x-button type="submit" variant="secondary" class="min-h-11">
                    Powiadom mnie, gdy pojawi się sklep w moim mieście
                </x-button>
            </form>
        @endif
    @endguest
</div>
