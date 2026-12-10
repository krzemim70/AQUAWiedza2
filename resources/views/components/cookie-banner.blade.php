@php
    $consentState = app(\App\Domain\Privacy\Contracts\ConsentState::class);
    $currentChoice = $consentState->current();
    $needsBanner = $currentChoice === null;
    $reopenSettings = request()->boolean('ustawienia-ciasteczek');
    $showBanner = $needsBanner || $reopenSettings;
    $personalizationChecked = $currentChoice?->personalization ?? false;
    $marketingChecked = $currentChoice?->marketing ?? false;
    $statisticsChecked = $currentChoice?->statistics ?? false;
    $settingsOpenUrl = request()->fullUrlWithQuery(['ustawienia-ciasteczek' => '1']).'#ustawienia-ciasteczek';
    $settingsCloseUrl = request()->fullUrlWithoutQuery(['ustawienia-ciasteczek']);
@endphp
<aside
    id="ustawienia-ciasteczek"
    class="cookie-banner"
    role="region"
    aria-labelledby="cookie-banner-title"
    data-cookie-banner
    data-needs-banner="{{ $needsBanner ? '1' : '0' }}"
    @if (! $showBanner) hidden @endif
>
    <div class="cookie-banner-inner">
        <form
            method="POST"
            action="{{ route('cookie-consent.store') }}"
            class="cookie-banner-form"
            data-cookie-form
        >
            @csrf
            <div class="cookie-banner-bar">
                <div class="cookie-banner-copy">
                    <h2 id="cookie-banner-title" class="cookie-banner-title" tabindex="-1">Ustawienia ciasteczek</h2>
                    <p class="cookie-banner-text">
                        Używamy niezbędnych ciasteczek do działania serwisu. Za Twoją zgodą możemy personalizować oferty, wyświetlać reklamy partnerów i zbierać statystyki.
                        <a href="{{ route('page', 'prywatnosc') }}">Polityka prywatności</a>.
                    </p>
                </div>
                <div class="cookie-banner-actions">
                    <button
                        type="submit"
                        name="action"
                        value="accept_all"
                        class="button button-secondary cookie-banner-btn"
                        data-cookie-action="accept_all"
                    >Akceptuj wszystkie</button>
                    <button
                        type="submit"
                        name="action"
                        value="necessary"
                        class="button button-secondary cookie-banner-btn"
                        data-cookie-action="necessary"
                    >Tylko niezbędne</button>
                    <a
                        href="{{ $settingsOpenUrl }}"
                        class="button button-secondary cookie-banner-btn"
                        aria-expanded="{{ $reopenSettings ? 'true' : 'false' }}"
                        aria-controls="cookie-settings-panel"
                        data-cookie-toggle
                    >Ustawienia</a>
                </div>
            </div>

            <div
                id="cookie-settings-panel"
                class="cookie-banner-panel"
                data-cookie-panel
                @if (! $reopenSettings) hidden @endif
            >
                <div class="cookie-banner-options">
                    <div class="cookie-banner-option">
                        <div>
                            <span class="cookie-banner-option-title">Niezbędne</span>
                            <p class="cookie-banner-option-desc">Utrzymują sesję, ochronę formularzy i zapisany wybór zgody. Zawsze aktywne.</p>
                        </div>
                        <span class="cookie-banner-required">Zawsze aktywne</span>
                    </div>

                    <label class="cookie-banner-option cookie-banner-toggle" for="cookie-consent-personalization">
                        <div>
                            <span class="cookie-banner-option-title">Personalizacja</span>
                            <p class="cookie-banner-option-desc">Zapamiętuje ostatnio oglądane pozycje katalogu i wybrane miasto, bez danych osobowych.</p>
                        </div>
                        <input
                            id="cookie-consent-personalization"
                            type="checkbox"
                            role="switch"
                            name="personalization"
                            value="1"
                            @checked($personalizationChecked)
                            data-cookie-personalization
                        >
                    </label>

                    <label class="cookie-banner-option cookie-banner-toggle" for="cookie-consent-statistics">
                        <div>
                            <span class="cookie-banner-option-title">Statystyki</span>
                            <p class="cookie-banner-option-desc">Pozwala mierzyć korzystanie z serwisu.</p>
                        </div>
                        <input id="cookie-consent-statistics" type="checkbox" role="switch" name="statistics" value="1" @checked($statisticsChecked) data-cookie-statistics>
                    </label>

                    <label class="cookie-banner-option cookie-banner-toggle" for="cookie-consent-marketing">
                        <div>
                            <span class="cookie-banner-option-title">Marketing</span>
                            <p class="cookie-banner-option-desc">Pozwala wyświetlać reklamy partnerów na stronach publicznych, bez stron prywatnych, procesu zakupowego i paneli.</p>
                        </div>
                        <input
                            id="cookie-consent-marketing"
                            type="checkbox"
                            role="switch"
                            name="marketing"
                            value="1"
                            @checked($marketingChecked)
                            data-cookie-marketing
                        >
                    </label>
                </div>

                <div class="cookie-banner-panel-actions">
                    <button
                        type="submit"
                        name="action"
                        value="custom"
                        class="button cookie-banner-save"
                        data-cookie-action="custom"
                    >Zapisz wybór</button>
                    <a
                        href="{{ $settingsCloseUrl }}"
                        class="button button-ghost cookie-banner-close"
                        data-cookie-close
                        @if ($needsBanner) hidden @endif
                    >Zamknij</a>
                </div>
            </div>

            <p class="cookie-banner-error" role="alert" data-cookie-error hidden></p>
            <p class="sr-only" role="status" aria-live="polite" data-cookie-status></p>
        </form>
    </div>
</aside>
