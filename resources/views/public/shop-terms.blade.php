@extends('layouts.public')

@section('title', 'Regulamin dla Sklepów — Aikwarium')
@section('description', 'Aktualny Regulamin dla Sklepów serwisu Aikwarium oraz zaplanowane zmiany.')

@section('content')
    @php
        $tz = (string) config('app.display_timezone');
    @endphp

    <div class="page-hero">
        <span class="eyebrow">Dla sklepów</span>
        <h1>Regulamin dla Sklepów</h1>
        @if ($selected === null)
            <p class="lead">Regulamin w przygotowaniu. Wróć tu wkrótce.</p>
            <p><a href="{{ route('home') }}">Wróć na stronę główną</a></p>
        @else
            <p class="lead">
                Wersja {{ $selected->version }} — obowiązuje od {{ $selected->effective_from->copy()->timezone($tz)->format('d.m.Y H:i') }}.
            </p>
        @endif
    </div>

    @if ($upcoming !== null)
        <div class="alert max-w-4xl" role="status" aria-live="polite">
            <p class="font-semibold text-ink">
                Zaplanowana zmiana regulaminu (wersja {{ $upcoming->version }})
            </p>
            <p>
                Nowa wersja wejdzie w życie {{ $upcoming->effective_from->copy()->timezone($tz)->format('d.m.Y H:i') }}.
                Podsumowanie zmian: {{ $upcoming->summary }}
            </p>
            @if ($selected === null || $selected->id !== $upcoming->id)
                <p class="mb-0">
                    <a href="{{ route('shops.terms.show', ['wersja' => $upcoming->version]) }}">Zobacz zaplanowaną wersję {{ $upcoming->version }}</a>
                </p>
            @endif
        </div>
    @endif

    @if ($selected !== null)
        @if ($isPreviewingVersion && $current !== null && $selected->id !== $current->id)
            <p class="mb-4 max-w-4xl">
                <a class="button button-secondary" href="{{ route('shops.terms.show') }}">Wróć do aktualnej wersji ({{ $current->version }})</a>
            </p>
        @endif

        <section aria-labelledby="shop-terms-title" class="max-w-4xl">
            <x-card>
                <h2 id="shop-terms-title">{{ $selected->title }}</h2>
                <p class="text-sm text-muted">
                    Wersja {{ $selected->version }} · wejście w życie: {{ $selected->effective_from->copy()->timezone($tz)->format('d.m.Y H:i') }}
                </p>
                @if ($selected->summary !== '')
                    <p class="font-medium text-ink">{{ $selected->summary }}</p>
                @endif
                <div class="mt-6 space-y-4 text-ink whitespace-pre-line">{{ $selected->body }}</div>
            </x-card>
        </section>
    @endif
@endsection
