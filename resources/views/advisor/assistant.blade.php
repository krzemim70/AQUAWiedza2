@extends('layouts.public')

@section('title', 'Asystent akwarysty | Aikwarium')
@section('description', 'Zadaj pytanie po polsku, aby przejść do doboru obsady, zgodności gatunków, pomiaru, zapasów lub kalkulatora.')
@section('main', 'page-shell advisor-shell')

@section('content')
    <div class="max-w-3xl space-y-6">
        <header>
            <p><a class="inline-flex min-h-11 items-center" href="{{ route('advisor') }}">&larr; Doradca</a></p>
            <h1>Asystent akwarysty</h1>
            <p class="lead">Wpisz pytanie po polsku. Rozpoznajemy zadanie i parametry wyłącznie na podstawie bazy wiedzy, bez zapisywania treści pytania.</p>
        </header>

        <p class="text-sm text-muted tabular-nums">
            @if ($quota->limit === null)
                Plan Pro: nielimitowane pytania Asystenta.
            @else
                Wykorzystane pytania dzisiaj (plan Free): {{ $quota->used }} / {{ $quota->limit }}.
            @endif
        </p>

        @if ($limitMessage !== null)
            <x-alert type="info" role="alert">{{ $limitMessage }}</x-alert>
            @include('account._pro-trial', ['proTrial' => $proTrial, 'tier' => auth()->user()->tier()])
        @elseif (! $quota->canQuery && $quota->message !== null)
            <x-alert type="info" role="status">{{ $quota->message }}</x-alert>
            @include('account._pro-trial', ['proTrial' => $proTrial, 'tier' => auth()->user()->tier()])
        @endif

        <form method="POST" action="{{ route('advisor.assistant.parse') }}" class="space-y-4">
            @csrf
            <div class="field">
                <label for="assistant-text">Twoje pytanie</label>
                <input
                    id="assistant-text"
                    type="text"
                    name="text"
                    value="{{ old('text', $queryText) }}"
                    maxlength="500"
                    required
                    @error('text') aria-invalid="true" aria-describedby="assistant-text-error" @enderror
                >
                @error('text')
                    <p id="assistant-text-error" class="field-error" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <x-button type="submit" class="min-h-11" :disabled="! $quota->canQuery">Sprawdź pytanie</x-button>
        </form>

        @if ($parsed !== null)
            <section class="rounded-lg border border-line bg-surface p-5 space-y-3" aria-labelledby="assistant-result-heading">
                <h2 id="assistant-result-heading" class="!mt-0">Rozpoznane zadanie</h2>
                <p>Intencja: <strong>{{ $parsed->intent }}</strong></p>
                @if ($parsed->notice !== null)
                    <x-alert type="info" role="status">{{ $parsed->notice }}</x-alert>
                @endif
                @if ($parsed->ambiguities !== [])
                    <ul>
                        @foreach ($parsed->ambiguities as $item)
                            <li>{{ $item['message'] }}</li>
                        @endforeach
                    </ul>
                @endif
                @if ($parsed->matchedRecords !== [])
                    <h3>Dopasowane rekordy bazy wiedzy</h3>
                    <ul>
                        @foreach ($parsed->matchedRecords as $record)
                            <li>{{ $record['name'] }} ({{ $record['id'] }})</li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </div>
@endsection
