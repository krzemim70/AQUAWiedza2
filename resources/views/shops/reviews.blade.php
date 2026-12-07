@extends('layouts.public')

@section('title', 'Opinie o sklepie '.$shop->name.' | Aikwarium')
@section('description', 'Zweryfikowane opinie klientów po odebranych zamówieniach w sklepie '.$shop->name.' w serwisie Aikwarium.')
@if (isset($canonicalUrl) && is_string($canonicalUrl))
    @section('canonical', $canonicalUrl)
@endif

@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode($jsonLd) !!}</script>
@endpush

@section('content')
    <nav aria-label="Ścieżka nawigacji" class="mb-6 text-sm text-muted">
        <ol class="m-0 flex list-none flex-wrap items-center gap-x-2 p-0">
            @foreach ($breadcrumbs as $crumb)
                @if ($loop->first)
                    <li><a href="{{ $crumb['url'] }}" class="inline-flex min-h-11 items-center">{{ $crumb['name'] }}</a></li>
                @elseif ($loop->last)
                    <li aria-current="page"><span aria-hidden="true">›</span> {{ $crumb['name'] }}</li>
                @else
                    <li><span aria-hidden="true">›</span> <a href="{{ $crumb['url'] }}" class="inline-flex min-h-11 items-center">{{ $crumb['name'] }}</a></li>
                @endif
            @endforeach
        </ol>
    </nav>

    <div class="mb-4">
        <x-button variant="secondary" :href="route('shops.show', $shop->slug)">
            <x-heroicon-o-arrow-left class="icon" aria-hidden="true" />
            Wróć do sklepu {{ $shop->name }}
        </x-button>
    </div>

    <h1 class="wrap-break-word">Opinie o sklepie {{ $shop->name }}</h1>
    <x-shop-rating :average="$rating->average" :count="$rating->count" />

    <div class="mt-6">
        @if ($reviews->isEmpty())
            <x-empty-state>
                <h2>Brak opublikowanych komentarzy</h2>
                <p>Opinie pojawiają się po odebranych zamówieniach w tym sklepie.</p>
                <x-button :href="route('shops.show', $shop->slug)">Zobacz oferty sklepu</x-button>
            </x-empty-state>
        @else
            <ul class="!m-0 list-none space-y-4 !p-0">
                @foreach ($reviews as $review)
                    <li>
                        <x-card>
                            <p class="flex flex-wrap items-center gap-x-3">
                                <strong>Ocena {{ $review->rating }} z 5</strong>
                                <time class="text-sm text-muted" datetime="{{ $review->created_at->toAtomString() }}">
                                    {{ $review->created_at->timezone(config('app.display_timezone'))->format('d.m.Y') }}
                                </time>
                            </p>
                            <p class="!mb-0 whitespace-pre-wrap wrap-anywhere">{{ $review->comment }}</p>
                        </x-card>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($reviews->hasPages())
            <nav aria-label="Strony opinii" class="mt-6 flex flex-wrap gap-3">
                @if ($reviews->previousPageUrl())
                    <x-button variant="secondary" :href="$reviews->previousPageUrl()">Poprzednia strona</x-button>
                @endif
                @if ($reviews->nextPageUrl())
                    <x-button variant="secondary" :href="$reviews->nextPageUrl()">Następna strona</x-button>
                @endif
            </nav>
        @endif
    </div>
@endsection
