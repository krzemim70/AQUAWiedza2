@extends('layouts.public')

@section('title', 'Moje konto | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>Moje konto</h1>
    @include('auth._messages')
    <p>E-mail: {{ $user->email }}</p>
    <p>Poziom konta: {{ $tier->label() }}@if ($tier === \App\Domain\IdentityAccess\Models\Tier::Fishroom) (do <time datetime="{{ $user->fishroom_ends_at->toIso8601String() }}">{{ $user->fishroom_ends_at->timezone(config('app.display_timezone'))->format('d.m.Y') }}</time>)@endif</p>
    @if ($shops->isNotEmpty())
        <p>Sklepy: {{ $shops->pluck('name')->join(', ') }}</p>
    @endif
    <div class="flex flex-wrap gap-2">
        <x-button variant="secondary" :href="route('account.notifications')">Powiadomienia</x-button>
        <x-button variant="secondary" :href="route('account.privacy')">Prywatność</x-button>
        <x-button variant="secondary" :href="route('account.service-requests.index')">Moje zgłoszenia usług</x-button>
        @if ($canWatch)
            <x-button variant="secondary" :href="route('watches.index')">Obserwowane rekordy</x-button>
        @endif
    </div>

    @include('account._pro-trial', ['proTrial' => $proTrial, 'tier' => $tier])

    <h2>Nazwa</h2>
    <form method="POST" action="{{ route('account.name') }}">
        @csrf
        <div class="field">
            <label for="account-name">Nazwa</label>
            <input id="account-name" type="text" name="name" value="{{ old('name', $user->name) }}" required autocomplete="name" @error('name') aria-invalid="true" aria-describedby="account-name-error" @enderror>
            @error('name')<p id="account-name-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p><x-button type="submit">Zapisz nazwę</x-button></p>
    </form>

    <h2>Miasto</h2>
    <form method="POST" action="{{ route('account.city') }}">
        @csrf
        <div class="field">
            <label for="account-city">Miasto (opcjonalnie)</label>
            <input id="account-city" type="text" name="city" value="{{ old('city', $user->city) }}" maxlength="100" autocomplete="address-level2" aria-describedby="account-city-hint{{ $errors->has('city') ? ' account-city-error' : '' }}" @error('city') aria-invalid="true" @enderror>
            <small id="account-city-hint">Do powiadomień o dostępności używamy aktualnego miasta z konta. Przy pustym polu sprawdzamy oferty z całej Polski.</small>
            @error('city')<p id="account-city-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p><x-button type="submit" variant="secondary">Zapisz miasto</x-button></p>
    </form>

    @include('account._notifications', [
        'settings' => $notificationSettings,
        'canManageNotifications' => $canManageNotifications,
        'redirectTo' => 'account',
    ])

    <section class="account-city-alerts" aria-labelledby="city-alerts-heading">
        <h2 id="city-alerts-heading">Powiadomienia o nowym sklepie w mieście</h2>
        @if (empty($cityShopAlerts))
            <p>Brak aktywnych próśb o powiadomienie.</p>
        @else
            <p><small>Gdy aktywna placówka sklepu pojawi się w wybranym mieście, wyślemy jedno powiadomienie e-mail i usuniemy prośbę.</small></p>
            <ul class="mb-4 divide-y divide-line border-y border-line">
                @foreach ($cityShopAlerts as $alert)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div>
                            <p class="font-medium">{{ $alert->cityLabel }}</p>
                            <p class="text-sm text-muted">
                                Dodano:
                                <time datetime="{{ \Illuminate\Support\Carbon::instance($alert->createdAt)->toIso8601String() }}">{{ \Illuminate\Support\Carbon::instance($alert->createdAt)->timezone(config('app.display_timezone'))->format('d.m.Y, H:i') }}</time>
                            </p>
                        </div>
                        <form method="POST" action="{{ route('city-alerts.destroy', $alert->id) }}">
                            @csrf
                            @method('DELETE')
                            <x-button type="submit" variant="secondary" class="min-h-11" :aria-label="'Usuń powiadomienie dla miasta '.$alert->cityLabel">Usuń</x-button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @if ($canPush)
        <section class="account-push" aria-labelledby="push-heading">
            <h2 id="push-heading">Powiadomienia push</h2>
            <p id="push-hint">Otrzymuj w przeglądarce codzienne przypomnienia o terminach w akwarium.</p>
            @if (! $pushGlobalEnabled)
                <p>Powiadomienia push są obecnie wyłączone w ustawieniach serwisu.</p>
            @elseif ($vapidPublicKey === '')
                <p>Powiadomienia push nie są jeszcze skonfigurowane na serwerze.</p>
            @else
                <div
                    data-push-widget
                    data-vapid-key="{{ $vapidPublicKey }}"
                    data-subscribe-url="{{ route('push.store') }}"
                    data-unsubscribe-url="{{ route('push.destroy') }}"
                    data-csrf="{{ csrf_token() }}"
                    data-enabled="{{ $pushEnabled ? '1' : '0' }}"
                >
                    <p data-push-nojs>Włączenie powiadomień push wymaga włączonej obsługi JavaScript w przeglądarce.</p>
                    <div data-push-controls hidden>
                        <button
                            type="button"
                            role="switch"
                            id="push-toggle"
                            class="push-switch"
                            aria-checked="{{ $pushEnabled && $pushSubscriptionCount > 0 ? 'true' : 'false' }}"
                            aria-describedby="push-hint"
                            data-push-toggle
                        >
                            <span class="push-switch-track" aria-hidden="true"><span class="push-switch-thumb"></span></span>
                            <span data-push-label>
                                {{ $pushEnabled && $pushSubscriptionCount > 0 ? 'Powiadomienia push: włączone' : 'Powiadomienia push: wyłączone' }}
                            </span>
                        </button>
                        <p class="push-status" role="status" aria-live="polite" data-push-status></p>
                    </div>
                </div>
            @endif
            <details class="advisor-details push-ios-guide">
                <summary>Instrukcja dla iPhone’a i iPada (iOS)</summary>
                <p>Na systemie iOS powiadomienia push działają po dodaniu Aikwarium do ekranu początkowego:</p>
                <ol class="push-ios-steps">
                    <li>Otwórz Aikwarium w przeglądarce Safari.</li>
                    <li>Stuknij przycisk „Udostępnij” na pasku Safari.</li>
                    <li>Wybierz „Dodaj do ekranu początkowego” i potwierdź.</li>
                    <li>Otwórz Aikwarium z ikony na ekranie początkowym, wejdź w „Moje konto” i włącz przełącznik powiadomień push.</li>
                </ol>
            </details>
        </section>
    @endif

    <section class="account-order-messages-prefs" aria-labelledby="order-messages-prefs-heading">
        <h2 id="order-messages-prefs-heading">Powiadomienia o wiadomościach w zamówieniach</h2>
        <p id="order-messages-prefs-hint"><small>Wysyłamy zbiorcze powiadomienia o nowych wiadomościach w zamówieniu (bez treści wiadomości w temacie e-maila).</small></p>
        <form method="POST" action="{{ route('account.order-messages-preferences') }}">
            @csrf
            <input type="hidden" name="order_messages_email" value="0">
            <div class="field">
                <label for="order-messages-email" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                    <input id="order-messages-email" type="checkbox" name="order_messages_email" value="1" class="shrink-0" @checked($orderMessagesEmailEnabled) aria-describedby="order-messages-prefs-hint">
                    <span>Otrzymuj e-maile o nowych wiadomościach w zamówieniach</span>
                </label>
            </div>
            @if ($canPush)
                <input type="hidden" name="order_messages_push" value="0">
                <div class="field">
                    <label for="order-messages-push" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                        <input id="order-messages-push" type="checkbox" name="order_messages_push" value="1" class="shrink-0" @checked($orderMessagesPushEnabled) aria-describedby="order-messages-prefs-hint">
                        <span>Otrzymuj powiadomienia push o nowych wiadomościach w zamówieniach</span>
                    </label>
                </div>
            @endif
            <p><x-button type="submit" variant="secondary">Zapisz powiadomienia</x-button></p>
        </form>
    </section>

    <section class="account-order-messages-prefs" aria-labelledby="service-requests-prefs-heading">
        <h2 id="service-requests-prefs-heading">Powiadomienia o zgłoszeniach usług</h2>
        <p id="service-requests-prefs-hint"><small>Wysyłamy powiadomienia o statusie zgłoszeń usług oraz zbiorcze powiadomienia o nowych wiadomościach (bez treści wiadomości w temacie e-maila).</small></p>
        <form method="POST" action="{{ route('account.service-requests-preferences') }}">
            @csrf
            <input type="hidden" name="service_requests_email" value="0">
            <div class="field">
                <label for="service-requests-email" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                    <input id="service-requests-email" type="checkbox" name="service_requests_email" value="1" class="shrink-0" @checked($serviceRequestsEmailEnabled) aria-describedby="service-requests-prefs-hint">
                    <span>Otrzymuj e-maile o zgłoszeniach usług i wiadomościach</span>
                </label>
            </div>
            @if ($canPush)
                <input type="hidden" name="service_requests_push" value="0">
                <div class="field">
                    <label for="service-requests-push" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                        <input id="service-requests-push" type="checkbox" name="service_requests_push" value="1" class="shrink-0" @checked($serviceRequestsPushEnabled) aria-describedby="service-requests-prefs-hint">
                        <span>Otrzymuj powiadomienia push o zgłoszeniach usług i wiadomościach</span>
                    </label>
                </div>
            @endif
            <p><x-button type="submit" variant="secondary">Zapisz powiadomienia o usługach</x-button></p>
        </form>
    </section>

    <section class="account-mobile-devices" aria-labelledby="mobile-devices-heading">
        <h2 id="mobile-devices-heading">Zalogowane urządzenia</h2>
        @if (empty($mobileDevices))
            <p>Brak zalogowanych urządzeń mobilnych.</p>
        @else
            <ul class="mb-4 divide-y divide-line border-y border-line">
                @foreach ($mobileDevices as $device)
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <div>
                            <p class="font-medium">{{ $device->name }}</p>
                            <p class="text-sm text-muted">
                                Utworzono:
                                @if ($device->createdAt)
                                    <time datetime="{{ $device->createdAt->toIso8601String() }}">{{ $device->createdAt->timezone(config('app.display_timezone'))->format('d.m.Y, H:i') }}</time>
                                @else
                                    brak danych
                                @endif
                                · Ostatnio użyto:
                                @if ($device->lastUsedAt)
                                    <time datetime="{{ $device->lastUsedAt->toIso8601String() }}">{{ $device->lastUsedAt->timezone(config('app.display_timezone'))->format('d.m.Y, H:i') }}</time>
                                @else
                                    brak danych
                                @endif
                            </p>
                        </div>
                        <form method="POST" action="{{ route('account.devices.destroy', $device->id) }}">
                            @csrf
                            @method('DELETE')
                            <x-button type="submit" variant="secondary" class="min-h-11">Wyloguj</x-button>
                        </form>
                    </li>
                @endforeach
            </ul>
            <form method="POST" action="{{ route('account.devices.destroy-all') }}">
                @csrf
                <p><x-button type="submit" variant="danger" class="min-h-11">Wyloguj wszędzie</x-button></p>
            </form>
        @endif
    </section>

    @if ($socialAccounts !== [])
        <h2>Logowanie przez Google i Apple</h2>
        @error('social')<x-alert type="error" role="alert">{{ $message }}</x-alert>@enderror
        <ul>
            @foreach ($socialAccounts as $provider)
                <li class="flex items-center gap-2">
                    <span>{{ \App\Domain\IdentityAccess\Models\SocialAccount::LABELS[$provider] ?? $provider }}</span>
                    <form method="POST" action="{{ route('account.social.destroy', $provider) }}">
                        @csrf
                        @method('DELETE')
                        <x-button type="submit" variant="secondary" class="min-h-11">Odłącz</x-button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    <h2>Hasło</h2>
    @if ($user->password === null)
        <p>To konto nie ma hasła. Aby je ustawić, wyloguj się i użyj „Nie pamiętam hasła” z adresem {{ $user->email }}.</p>
    @else
    <form method="POST" action="{{ route('account.password') }}">
        @csrf
        <div class="field">
            <label for="account-current-password">Obecne hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="account-current-password" class="!mt-0 flex-1" type="password" name="current_password" required autocomplete="current-password" @error('current_password') aria-invalid="true" aria-describedby="account-current-password-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="account-current-password" aria-pressed="false" aria-controls="account-current-password">Pokaż hasło</x-button>
            </div>
            @error('current_password')<p id="account-current-password-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="account-password">Nowe hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="account-password" class="!mt-0 flex-1" type="password" name="password" required autocomplete="new-password" @error('password') aria-invalid="true" aria-describedby="account-password-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="account-password" aria-pressed="false" aria-controls="account-password">Pokaż hasło</x-button>
            </div>
            @error('password')<p id="account-password-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="account-password-confirmation">Powtórz nowe hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="account-password-confirmation" class="!mt-0 flex-1" type="password" name="password_confirmation" required autocomplete="new-password" @error('password_confirmation') aria-invalid="true" aria-describedby="account-password-confirmation-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="account-password-confirmation" aria-pressed="false" aria-controls="account-password-confirmation">Pokaż hasło</x-button>
            </div>
            @error('password_confirmation')<p id="account-password-confirmation-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p><x-button type="submit" variant="secondary">Zmień hasło</x-button></p>
    </form>
    @endif
</div>
@endsection
