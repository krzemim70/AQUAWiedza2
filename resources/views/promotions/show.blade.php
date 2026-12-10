@extends('layouts.public')

@section('title', $campaign->name.' | Promocje | Aikwarium')

@section('description', $campaign->description !== null ? \Illuminate\Support\Str::limit($campaign->description, 160, '…', preserveWords: true) : $campaign->name.': aktualne oferty promocyjne sklepów akwarystycznych z najniższą ceną z 30 dni przed obniżką.')

@if ($filterState->hasExplicitFiltersOrSort)
    @section('robots', 'noindex,follow')
@else
    @section('canonical', $filterState->canonicalUrl)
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

    @php
        $campaignStarts = \Illuminate\Support\Carbon::instance($campaign->startsAt)->timezone($displayTimezone);
        $campaignEnds = \Illuminate\Support\Carbon::instance($campaign->endsAt)->timezone($displayTimezone);
        $summaryPrefix = $selectedCity !== null ? 'Miasto: '.$selectedCity : 'Cała Polska';
        $summaryText = $summaryPrefix.' · Liczba ofert: '.$paginator->total();
        $allPolandParams = ['miasto' => 'wszystkie'] + ($selectedArea !== null ? ['obszar' => $selectedArea->value] : []);
    @endphp
    <div class="page-hero">
        <p class="!mb-2 text-sm font-medium text-aqua-700">{{ $campaign->badgeText }}</p>
        <h1>{{ $campaign->name }}</h1>
        @if ($campaign->description !== null)
            <p class="lead">{{ $campaign->description }}</p>
        @endif
        <p class="text-sm text-muted">
            Termin kampanii:
            <time datetime="{{ $campaignStarts->toIso8601String() }}">{{ $campaignStarts->format('d.m.Y H:i') }}</time>
            do
            <time datetime="{{ $campaignEnds->toIso8601String() }}">{{ $campaignEnds->format('d.m.Y H:i') }}</time>
        </p>
        <div class="mt-4">
            <x-button variant="secondary" :href="route('promotions.index')">
                <x-heroicon-o-arrow-left class="icon" aria-hidden="true" />
                Wszystkie promocje
            </x-button>
        </div>
    </div>

    <x-listing-shell
        :filter-state="$filterState"
        :areas="$areas"
        :sorts="$sorts"
        ad-slot="promotions_sidebar"
        :action="route('promotions.show', $campaign->slug)"
        all-cities-value="wszystkie"
        sidebar-submit-variant="primary"
        drawer-id="campaign-filters-dialog"
        :summary-text="$summaryText"
    >
        @include('promotions._offers', [
            'heading' => 'Oferty w kampanii',
            'cards' => $cards,
            'shippingFallback' => $shippingFallback ?? false,
            'shippingFallbackCards' => $shippingFallbackCards ?? [],
            'showCityAlert' => $showCityAlert ?? false,
            'cityAlertCity' => $cityAlertCity ?? null,
            'cityAlertRequested' => $cityAlertRequested ?? false,
            'paginator' => $paginator,
            'filterState' => $filterState,
            'selectedCity' => $selectedCity,
            'selectedArea' => $selectedArea,
            'canCart' => $canCart,
            'guest' => $guest,
            'loginUrl' => $loginUrl,
            'allPolandUrl' => route('promotions.show', ['campaign' => $campaign->slug] + $allPolandParams),
        ])
    </x-listing-shell>
@endsection
