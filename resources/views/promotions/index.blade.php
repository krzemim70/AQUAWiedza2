@extends('layouts.public')

@section('title', 'Promocje | Aikwarium')

@section('description', 'Aktualne promocje i kampanie promocyjne w lokalnych sklepach akwarystycznych z najniższą ceną z ostatnich 30 dni przed obniżką.')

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

    <div class="page-hero">
        <h1>Aktualne promocje</h1>
        <p class="lead">
            Przeglądaj bieżące obniżki w lokalnych sklepach akwarystycznych. Przy każdej ofercie podajemy najniższą cenę z ostatnich 30 dni przed obniżką lub od rozpoczęcia sprzedaży.
        </p>
    </div>

    @php
        $summaryPrefix = $selectedCity !== null ? 'Miasto: '.$selectedCity : 'Cała Polska';
        $summaryText = $summaryPrefix.' · Liczba ofert: '.$paginator->total();
        $allPolandParams = ['miasto' => 'wszystkie'] + ($selectedArea !== null ? ['obszar' => $selectedArea->value] : []);
    @endphp

    <x-listing-shell
        :filter-state="$filterState"
        :areas="$areas"
        :sorts="$sorts"
        ad-slot="promotions_sidebar"
        :action="route('promotions.index')"
        all-cities-value="wszystkie"
        sidebar-submit-variant="primary"
        drawer-id="promotions-filters-dialog"
        :summary-text="$summaryText"
    >
        @if ($campaigns !== [])
            <section aria-labelledby="active-campaigns-heading" class="mb-8">
                <h2 id="active-campaigns-heading">Trwające kampanie promocyjne</h2>
                <ul class="mt-4 grid list-none gap-6 p-0 sm:grid-cols-2">
                    @foreach ($campaigns as $campaign)
                        @php
                            $campaignEnds = \Illuminate\Support\Carbon::instance($campaign->endsAt)->copy()->subSecond()->timezone($displayTimezone);
                        @endphp
                        <li class="card flex min-w-0 flex-col justify-between gap-4">
                            <div class="space-y-2">
                                <span class="inline-flex items-center rounded-md border border-aqua bg-aqua-50 px-2 py-1 text-xs font-medium text-aqua-700">
                                    {{ $campaign->badgeText }}
                                </span>
                                <h3 class="!mb-0 text-xl">
                                    <a href="{{ route('promotions.show', $campaign->slug) }}" class="inline-flex min-h-11 items-center text-ink hover:text-aqua">
                                        {{ $campaign->name }}
                                    </a>
                                </h3>
                                @if ($campaign->description !== null)
                                    <p class="!mb-0 text-sm text-text-2">{{ \Illuminate\Support\Str::limit($campaign->description, 160) }}</p>
                                @endif
                                <p class="!mb-0 text-xs text-muted">
                                    Obowiązuje do <time datetime="{{ $campaignEnds->toIso8601String() }}">{{ $campaignEnds->format('d.m.Y') }}</time>
                                </p>
                            </div>
                            <div>
                                <x-button variant="secondary" :href="route('promotions.show', $campaign->slug)">
                                    Zobacz oferty kampanii
                                    <x-heroicon-o-arrow-right class="icon" aria-hidden="true" />
                                </x-button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @include('promotions._offers', [
            'heading' => 'Oferty w promocji',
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
            'allPolandUrl' => route('promotions.index', $allPolandParams),
        ])
    </x-listing-shell>
@endsection
