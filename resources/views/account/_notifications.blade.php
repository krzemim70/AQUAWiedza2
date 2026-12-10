@php
    $redirectTarget = $redirectTo ?? 'notifications';
    $regularCategories = array_filter(
        $settings->categories,
        static fn (array $item): bool => ! $item['requires_marketing_consent'],
    );
    $marketingCategory = $settings->categories['marketing'] ?? null;
@endphp

<section id="powiadomienia" class="space-y-6 scroll-mt-24" aria-labelledby="notifications-prefs-heading">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="notifications-prefs-heading" class="!mb-0">Powiadomienia e-mail, cisza nocna i limit dzienny</h2>
        @if ($redirectTarget === 'account')
            <a href="{{ route('account.notifications') }}" class="inline-flex min-h-11 items-center text-sm underline">Otwórz na osobnym ekranie</a>
        @endif
    </div>

    <p class="text-sm text-muted">
        Wybierz, o czym mamy pisać na e-mail. Zamówienia i bezpieczeństwo konta są zawsze wysyłane jako wiadomości transakcyjne, z poszanowaniem ciszy nocnej dla niepilnych komunikatów.
    </p>

    @if (! $canManageNotifications)
        <p class="text-sm text-muted">Zmiana ustawień powiadomień jest obecnie niedostępna dla tego konta.</p>
    @else
        <form method="POST" action="{{ route('account.notifications.update') }}" class="space-y-6">
            @csrf
            <input type="hidden" name="redirect_to" value="{{ $redirectTarget }}">

            <fieldset class="space-y-2">
                <legend class="mb-2 text-base font-semibold">Kategorie powiadomień e-mail</legend>
                <ul class="m-0 list-none divide-y divide-line border-y border-line p-0">
                    @foreach ($regularCategories as $code => $category)
                        <li class="py-3">
                            @if ($category['transactional'])
                                <div class="flex items-start gap-3">
                                    <input
                                        id="notif-cat-{{ $code }}"
                                        type="checkbox"
                                        checked
                                        disabled
                                        class="mt-1 shrink-0"
                                        aria-describedby="notif-cat-{{ $code }}-desc"
                                    >
                                    <div class="min-w-0">
                                        <label for="notif-cat-{{ $code }}" class="!mb-0 font-medium">
                                            {{ $category['label'] }}
                                            <span class="ml-1 inline-block rounded border border-line px-2 py-0.5 text-xs font-medium text-muted">Zawsze aktywne</span>
                                        </label>
                                        <p id="notif-cat-{{ $code }}-desc" class="!mb-0 mt-1 text-sm text-muted">{{ $category['description'] }}</p>
                                    </div>
                                </div>
                            @else
                                <input type="hidden" name="categories[{{ $code }}]" value="0">
                                <label for="notif-cat-{{ $code }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3">
                                    <input
                                        id="notif-cat-{{ $code }}"
                                        type="checkbox"
                                        name="categories[{{ $code }}]"
                                        value="1"
                                        class="mt-1 shrink-0"
                                        @checked((bool) old("categories.{$code}", $category['email']))
                                        aria-describedby="notif-cat-{{ $code }}-desc"
                                    >
                                    <span class="min-w-0">
                                        <span class="block font-medium">{{ $category['label'] }}</span>
                                        <span id="notif-cat-{{ $code }}-desc" class="mt-0.5 block text-sm text-muted">{{ $category['description'] }}</span>
                                    </span>
                                </label>
                            @endif
                            @error("categories.{$code}")
                                <p class="field-error mt-1" role="alert">{{ $message }}</p>
                            @enderror
                        </li>
                    @endforeach
                </ul>
            </fieldset>

            @if ($marketingCategory !== null)
                <fieldset class="space-y-2 rounded-md border border-line p-4">
                    <legend class="px-1 text-base font-semibold">Zgoda marketingowa (osobno)</legend>
                    <input type="hidden" name="categories[marketing]" value="0">
                    <label for="notif-cat-marketing" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3">
                        <input
                            id="notif-cat-marketing"
                            type="checkbox"
                            name="categories[marketing]"
                            value="1"
                            class="mt-1 shrink-0"
                            @checked((bool) old('categories.marketing', $marketingCategory['email']))
                            aria-describedby="notif-cat-marketing-desc"
                        >
                        <span class="min-w-0">
                            <span class="block font-medium">{{ $marketingCategory['label'] }}</span>
                            <span id="notif-cat-marketing-desc" class="mt-0.5 block text-sm text-muted">
                                {{ $marketingCategory['description'] }}
                                Stan zgody marketingowej: {{ $marketingCategory['marketing_consent_granted'] ? 'udzielona' : 'brak zgody' }}.
                            </span>
                        </span>
                    </label>
                    @error('categories.marketing')
                        <p class="field-error mt-1" role="alert">{{ $message }}</p>
                    @enderror
                </fieldset>
            @endif

            <fieldset class="space-y-4">
                <legend class="mb-2 text-base font-semibold">Cisza nocna</legend>
                <p id="quiet-hours-hint" class="!mb-0 text-sm text-muted">
                    W godzinach ciszy nocnej (strefa {{ $settings->timezone }}) powiadomienia nietransakcyjne oraz niepilne powiadomienia o zamówieniach są opóźniane do jej zakończenia.
                </p>
                <input type="hidden" name="quiet_hours_enabled" value="0">
                <label for="notif-quiet-enabled" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-3">
                    <input
                        id="notif-quiet-enabled"
                        type="checkbox"
                        name="quiet_hours_enabled"
                        value="1"
                        class="shrink-0"
                        @checked((bool) old('quiet_hours_enabled', $settings->quietHoursEnabled))
                        aria-describedby="quiet-hours-hint"
                    >
                    <span>Włącz ciszę nocną</span>
                </label>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="field !mb-0">
                        <label for="notif-quiet-start">Początek ciszy nocnej</label>
                        <input
                            id="notif-quiet-start"
                            type="time"
                            name="quiet_hours_start"
                            value="{{ old('quiet_hours_start', $settings->quietHoursStart) }}"
                            class="min-h-11"
                            @error('quiet_hours_start') aria-invalid="true" aria-describedby="notif-quiet-start-error" @enderror
                        >
                        @error('quiet_hours_start')
                            <p id="notif-quiet-start-error" class="field-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="field !mb-0">
                        <label for="notif-quiet-end">Koniec ciszy nocnej</label>
                        <input
                            id="notif-quiet-end"
                            type="time"
                            name="quiet_hours_end"
                            value="{{ old('quiet_hours_end', $settings->quietHoursEnd) }}"
                            class="min-h-11"
                            @error('quiet_hours_end') aria-invalid="true" aria-describedby="notif-quiet-end-error" @enderror
                        >
                        @error('quiet_hours_end')
                            <p id="notif-quiet-end-error" class="field-error" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
            </fieldset>

            <div class="field">
                <label for="notif-daily-limit">Dzienny limit powiadomień nietransakcyjnych</label>
                <input
                    id="notif-daily-limit"
                    type="number"
                    name="daily_limit"
                    min="0"
                    max="{{ $settings->maxDailyLimit }}"
                    step="1"
                    value="{{ old('daily_limit', $settings->dailyLimit) }}"
                    class="min-h-11 max-w-40 tabular-nums"
                    aria-describedby="notif-daily-limit-hint{{ $errors->has('daily_limit') ? ' notif-daily-limit-error' : '' }}"
                    @error('daily_limit') aria-invalid="true" @enderror
                >
                <small id="notif-daily-limit-hint" class="mt-1 block text-sm text-muted">
                    Dozwolony zakres: od 0 do {{ $settings->maxDailyLimit }} dziennie (domyślnie {{ $settings->defaultDailyLimit }}). Nadmiarowe powiadomienia nietransakcyjne z danego dnia są pomijane. Zamówienia i bezpieczeństwo konta nie wliczają się do limitu.
                </small>
                @error('daily_limit')
                    <p id="notif-daily-limit-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>

            <p class="!mb-0">
                <x-button type="submit" :variant="$redirectTarget === 'notifications' ? 'primary' : 'secondary'" class="min-h-11">
                    Zapisz ustawienia powiadomień
                </x-button>
            </p>
        </form>
    @endif
</section>
