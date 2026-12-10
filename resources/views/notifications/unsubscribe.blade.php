@extends('layouts.public')

@section('title', 'Wypisanie z powiadomień | Aikwarium')

@push('head')
    <meta name="referrer" content="no-referrer">
@endpush

@section('content')
<div class="auth-card space-y-4">
    <h1>Wypisanie z powiadomień</h1>
    <p role="status" aria-live="polite">
        @if ($confirmUrl)
            Czy wyłączyć powiadomienia e-mail dla kategorii: <strong>{{ $topicLabel }}</strong>?
        @elseif ($updated)
            Wyłączono powiadomienia e-mail dla kategorii: <strong>{{ $topicLabel }}</strong>.
        @else
            Ten link nie dotyczy aktywnego konta lub tej kategorii nie można wyłączyć.
        @endif
    </p>
    @if ($confirmUrl)
        <form method="POST" action="{{ $confirmUrl }}">
            @csrf
            <x-button>Wypisz mnie</x-button>
        </form>
    @endif
    <div class="flex flex-wrap gap-3">
        <x-button :href="route('account.notifications')">Zarządzaj powiadomieniami</x-button>
        <x-button variant="secondary" :href="route('home')">Wróć na stronę główną</x-button>
    </div>
</div>
@endsection
