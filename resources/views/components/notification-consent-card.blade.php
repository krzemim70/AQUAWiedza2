@props([
    'topic',
    'returnTo' => null,
])

@php
    $resolvedTopic = $topic instanceof \App\Domain\Notifications\Topic
        ? $topic
        : \App\Domain\Notifications\Topic::tryFrom((string) $topic);
    $question = $resolvedTopic?->consentQuestion();
    $resolvedReturnTo = is_string($returnTo) && $returnTo !== '' ? $returnTo : request()->getRequestUri();
@endphp

@if ($resolvedTopic !== null && $question !== null)
    <aside
        class="rounded-md border border-line bg-surface p-4 space-y-3"
        role="region"
        aria-labelledby="notification-consent-{{ $resolvedTopic->value }}"
        data-notification-consent-card="{{ $resolvedTopic->value }}"
    >
        <p id="notification-consent-{{ $resolvedTopic->value }}" class="!mb-0 font-medium">
            {{ $question }}
        </p>
        <p class="!mb-0 text-sm text-muted">
            Możesz to później zmienić w ustawieniach powiadomień w Moim koncie.
        </p>
        <div class="flex flex-wrap gap-3">
            <form method="POST" action="{{ route('account.notifications.consent') }}" class="!m-0">
                @csrf
                <input type="hidden" name="topic" value="{{ $resolvedTopic->value }}">
                <input type="hidden" name="allow" value="1">
                <input type="hidden" name="return_to" value="{{ $resolvedReturnTo }}">
                <x-button type="submit" class="min-h-11">Tak, wysyłaj e-maile</x-button>
            </form>
            <form method="POST" action="{{ route('account.notifications.consent') }}" class="!m-0">
                @csrf
                <input type="hidden" name="topic" value="{{ $resolvedTopic->value }}">
                <input type="hidden" name="allow" value="0">
                <input type="hidden" name="return_to" value="{{ $resolvedReturnTo }}">
                <x-button type="submit" variant="secondary" class="min-h-11">Nie, dziękuję</x-button>
            </form>
        </div>
    </aside>
@endif
