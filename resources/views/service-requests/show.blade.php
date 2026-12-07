@extends('layouts.public')

@section('title', 'Zgłoszenie usługi '.$serviceRequest->public_id.' | Aikwarium')

@section('content')
    @php
        $tz = config('app.display_timezone');
        $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $priceText = $serviceRequest->price_to_grosze !== null && $serviceRequest->price_to_grosze > $serviceRequest->price_from_grosze
            ? $money($serviceRequest->price_from_grosze).' do '.$money($serviceRequest->price_to_grosze).' / '.$serviceRequest->price_unit->unitSuffix()
            : 'od '.$money($serviceRequest->price_from_grosze).' / '.$serviceRequest->price_unit->unitSuffix();
    @endphp

    <p><a href="{{ route('account.service-requests.index') }}" class="inline-flex min-h-11 items-center">Wszystkie zgłoszenia usług</a></p>
    <h1>Zgłoszenie usługi: {{ $serviceRequest->service_title }}</h1>

    @if (session('status'))
        <x-alert role="status" aria-live="polite">{{ session('status') }}</x-alert>
    @endif
    @if ($errors->any())
        <x-alert type="error" role="alert">{{ $errors->first() }}</x-alert>
    @endif

    <x-card class="mb-6">
        <h2>Status: {{ $serviceRequest->state->label() }}</h2>
        <p><strong>Numer zgłoszenia:</strong> <span class="tabular-nums">{{ $serviceRequest->public_id }}</span></p>
        <p><strong>Firma:</strong> {{ $serviceRequest->shop->name }}</p>
        <p><strong>Cena orientacyjna:</strong> <span class="tabular-nums">{{ $priceText }}</span></p>
        <p><strong>Tryb realizacji:</strong> {{ $serviceRequest->service_mode->label() }}</p>
        <p><strong>Miejscowość:</strong> {{ $serviceRequest->city }}</p>
        <p><strong>Preferowana data:</strong> {{ $serviceRequest->preferred_date !== null ? $serviceRequest->preferred_date->format('d.m.Y') : 'brak danych' }}</p>
        <p><strong>Preferowana pora:</strong> {{ $serviceRequest->contactVisible() && filled($serviceRequest->preferred_time_note) ? $serviceRequest->preferred_time_note : 'brak danych' }}</p>
        <p><strong>Pojemność zbiornika:</strong> {{ $serviceRequest->tank_volume_l !== null ? $serviceRequest->tank_volume_l.' l' : 'brak danych' }}</p>
        <p class="mb-0">
            <strong>Opis zlecenia:</strong>
            @if ($serviceRequest->contactVisible())
                {{ filled($serviceRequest->description) ? $serviceRequest->description : 'brak danych' }}
            @else
                Dane usunięte po okresie przechowywania.
            @endif
        </p>

        @if ($serviceRequest->state === \App\Domain\Shops\Services\Models\ServiceRequestState::Rejected && $serviceRequest->contactVisible() && filled($serviceRequest->rejection_reason))
            <p class="mt-4 mb-0"><strong>Powód odrzucenia:</strong> {{ $serviceRequest->rejection_reason }}</p>
        @endif

        @if ($serviceRequest->state === \App\Domain\Shops\Services\Models\ServiceRequestState::Cancelled && $serviceRequest->contactVisible() && filled($serviceRequest->cancellation_reason))
            <p class="mt-4 mb-0"><strong>Powód anulowania:</strong> {{ $serviceRequest->cancellation_reason }}</p>
        @endif
    </x-card>

    <x-card id="wiadomosci" class="mb-6" role="region" aria-labelledby="service-request-messages-heading">
        <h2 id="service-request-messages-heading">Wiadomości z firmą {{ $serviceRequest->shop->name }}</h2>
        <div class="order-messages-list" role="log" aria-live="polite" aria-relevant="additions text">
            @if ($serviceRequest->messages->isEmpty())
                <p class="text-muted">Brak wiadomości w tym zgłoszeniu. Możesz doprecyzować szczegóły poniżej.</p>
            @else
                <ol class="order-messages-thread">
                    @foreach ($serviceRequest->messages as $message)
                        <li class="order-message-item order-message-{{ $message->author_role->value }}">
                            <p class="order-message-meta">
                                <strong>{{ $message->author_role === \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::Customer ? 'Ty' : ($message->author_role === \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::Shop ? $serviceRequest->shop->name : 'System') }}</strong>
                                · <time datetime="{{ $message->created_at->toIso8601String() }}">{{ $message->created_at->timezone($tz)->format('d.m.Y H:i') }}</time>
                                @if ($message->author_role === \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::Customer)
                                    · <span>{{ $message->read_at !== null ? 'Przeczytano przez firmę' : 'Wysłano' }}</span>
                                @endif
                            </p>
                            @if ($message->bodyVisible($serviceRequest))
                                <p class="order-message-body">{{ $message->body }}</p>
                            @else
                                <p class="order-message-body text-muted"><em>Treść wiadomości usunięta po okresie przechowywania.</em></p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>

        @if ($canSendMessage ?? false)
            <form method="POST" action="{{ route('account.service-requests.messages.store', $serviceRequest->id) }}" class="mt-4">
                @csrf
                <div class="field">
                    <label for="service-request-message-body">Napisz wiadomość do usługodawcy</label>
                    <textarea
                        id="service-request-message-body"
                        name="body"
                        rows="3"
                        maxlength="{{ $messageMaxLength ?? 1000 }}"
                        required
                        aria-describedby="service-request-message-help{{ $errors->has('body') ? ' service-request-message-error' : '' }}"
                        @error('body') aria-invalid="true" @enderror
                    >{{ old('body') }}</textarea>
                    <p id="service-request-message-help"><small>Maksymalnie {{ $messageMaxLength ?? 1000 }} znaków. Linki wyświetlają się jako zwykły tekst.</small></p>
                    @error('body')
                        <p id="service-request-message-error" class="field-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <x-button type="submit">Wyślij wiadomość</x-button>
            </form>
        @else
            <p class="mt-4 mb-0 text-muted">{{ $sendMessageReason ?? 'Wysyłanie nowych wiadomości jest zablokowane. Wątek jest dostępny wyłącznie do odczytu.' }}</p>
        @endif
    </x-card>

    <x-card class="mb-6">
        <h2>Przebieg</h2>
        <ol>
            @foreach ($serviceRequest->events as $event)
                <li>
                    <time class="tabular-nums" datetime="{{ $event->occurred_at->toIso8601String() }}">{{ $event->occurred_at->timezone($tz)->format('d.m.Y H:i') }}</time>: {{ $event->to_state->label() }}
                </li>
            @endforeach
        </ol>
    </x-card>

    @if ($canReview)
        <p><x-button :href="route('account.service-requests.review.create', $serviceRequest->id)">Oceń firmę</x-button></p>
    @endif

    @if ($canCancel)
        <form method="POST" action="{{ route('account.service-requests.cancel', $serviceRequest->id) }}" data-confirm="Anulować to zgłoszenie usługi?">
            @csrf
            <x-button type="submit" variant="secondary">Anuluj zgłoszenie</x-button>
        </form>
    @endif
@endsection
