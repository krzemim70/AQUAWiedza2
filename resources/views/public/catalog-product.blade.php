@extends('layouts.public')

@section('title', $entry->name.' | Aikwarium')

@section('description', $metaDescription)
@section('og_type', 'product')
@if ($photo !== null)
    @section('image', $photo['url'])
    @if ($photoDimensions !== null)
        @section('image_width', (string) $photoDimensions['width'])
        @section('image_height', (string) $photoDimensions['height'])
    @endif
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

    @if ($returnTo)
        <x-button variant="secondary" :href="$returnTo" class="mb-6">
            <x-heroicon-o-arrow-left class="icon" aria-hidden="true" /> Wróć do wyników
        </x-button>
    @endif

    @include('auth._messages')

    <div class="grid items-start gap-8 lg:grid-cols-12 lg:gap-12">
        <figure class="catalog-product-photo m-0 lg:col-span-7">
            @if ($photo)
                <img src="{{ $photo['url'] }}" alt="{{ $entry->name }}" width="800" height="600" fetchpriority="high" decoding="async"
                    class="aspect-[4/3] w-full rounded-lg border border-line bg-tint object-contain">
                @if (($photo['is_test'] ?? false) || ($photo['shop_name'] ?? null) || $photo['author'] || $photo['licence'])
                    <figcaption class="mt-2 text-sm text-muted">
                        @if ($photo['is_test'] ?? false) Zdjęcie poglądowe @endif
                        @if (($photo['is_test'] ?? false) && (($photo['shop_name'] ?? null) || $photo['author'] || $photo['licence'])) · @endif
                        @if ($photo['shop_name'] ?? null)
                            Zdjęcie: {{ $photo['shop_name'] }}
                            @if ($photo['author'] && $photo['author'] !== $photo['shop_name']) · Autor zdjęcia: {{ $photo['author'] }} @endif
                            @if ($photo['licence']) · Licencja: {{ $photo['licence'] }} @endif
                        @else
                            @if ($photo['author']) Autor zdjęcia: {{ $photo['author'] }} @endif
                            @if ($photo['author'] && $photo['licence']) · @endif
                            @if ($photo['licence']) Licencja: {{ $photo['licence'] }} @endif
                        @endif
                    </figcaption>
                @endif
                @if (($photo['is_shop'] ?? false) && isset($photo['id']))
                    @if (session('photo_report_status'))
                        <x-alert type="success" role="status" class="mt-3">{{ session('photo_report_status') }}</x-alert>
                    @endif
                    <details class="mt-3" @if ($errors->photoReport->any() || old('_photo_report')) open @endif>
                        <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-aqua-700 underline underline-offset-4">
                            Zgłoś błędne zdjęcie
                        </summary>
                        <form method="POST" action="{{ route('catalog.photo.report', [$entry->area->value, $entry->id, $photo['id']]) }}" class="mt-3 rounded-lg border border-line bg-tint p-4">
                            @csrf
                            <input type="hidden" name="_photo_report" value="1">
                            @if ($errors->photoReport->any())
                                <x-alert type="error" role="alert">{{ $errors->photoReport->first() }}</x-alert>
                            @endif
                            <div class="field">
                                <label for="photo-report-reason-{{ $photo['id'] }}">Powód zgłoszenia</label>
                                <select id="photo-report-reason-{{ $photo['id'] }}" name="reason" required
                                    @if ($errors->photoReport->has('reason')) aria-invalid="true" @endif>
                                    @foreach (\App\Domain\KnowledgeBase\Models\PhotoReportReason::options() as $reasonKey => $reasonLabel)
                                        <option value="{{ $reasonKey }}" @selected(old('reason') === $reasonKey)>{{ $reasonLabel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label for="photo-report-description-{{ $photo['id'] }}">Opis (opcjonalny)</label>
                                <textarea id="photo-report-description-{{ $photo['id'] }}" name="description" rows="3" maxlength="1000"
                                    @if ($errors->photoReport->has('description')) aria-invalid="true" @endif>{{ old('description') }}</textarea>
                            </div>
                            <x-button type="submit" variant="secondary">Wyślij zgłoszenie</x-button>
                        </form>
                    </details>
                @endif
            @else
                <div class="flex aspect-[4/3] w-full items-center justify-center rounded-lg border border-line bg-tint p-6 text-center text-sm text-muted">
                    <span>Zdjęcie w przygotowaniu</span>
                </div>
            @endif
        </figure>

        <div class="min-w-0 space-y-6 lg:sticky lg:top-24 lg:col-span-5">
            <div>
                <h1 class="wrap-break-word">{{ $entry->name }}</h1>
                @if ($entry->nameLatin)
                    <p class="latin-name text-lg" lang="la">{{ $entry->nameLatin }}</p>
                @endif
                @if ($entry->area === \App\Domain\KnowledgeBase\Models\Area::Fauna)
                    <div class="mt-4">
                        <x-button variant="secondary" :href="route('advisor.together', ['gatunki' => $entry->id])">
                            <x-heroicon-o-scale class="icon" aria-hidden="true" />
                            Czy może być z innymi gatunkami?
                        </x-button>
                    </div>
                @endif
            </div>

            @if ($parameters)
                <x-card class="min-w-0">
                    <h2>Parametry</h2>
                    <dl class="!mb-0">
                        @foreach ($parameters as $label => $value)
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd class="wrap-break-word">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-card>
            @endif

            @if ($entry->area === \App\Domain\KnowledgeBase\Models\Area::Fauna)
                <x-card class="min-w-0">
                    <h2>Dane gatunku ze źródłem</h2>
                    <dl class="!mb-0">
                        @foreach (\App\View\CatalogDetails::faunaSpecs($faunaSpec ?? null) as $specLabel => $specValue)
                            <div>
                                <dt>{{ $specLabel }}</dt>
                                <dd class="wrap-break-word">{{ $specValue }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if (($faunaSpec ?? null) !== null)
                        <p class="mt-3 mb-0 text-xs text-muted">
                            Źródło danych: {{ $faunaSpec->sourceKind->label() }}@if ($faunaSpec->sourceRef) ({{ $faunaSpec->sourceRef }})@endif
                        </p>
                    @endif
                </x-card>
            @endif
        </div>
    </div>

    <div class="mt-8">
        @include('advisor._card-actions', [
            'area' => $entry->area, 'id' => $entry->id, 'name' => $entry->name,
            'variant' => 'full', 'cardEntry' => $entry, 'cardOffers' => $offers, 'productPage' => true,
            'nearbyOnly' => request()->query('oferty') === 'okolica',
        ])
    </div>

    <x-recommendation-section
        :items="$similarCards ?? []"
        title="Podobne"
        subtitle="Pozycje z tego samego obszaru o zgodnych parametrach w bazie wiedzy."
        heading-id="product-similar-title"
        section-key="similar"
        :can-cart="$canCart ?? false"
        :guest="$guest ?? true"
        :login-url="$loginUrl ?? route('login')"
    />

    <x-recommendation-section
        :items="$complementaryCards ?? []"
        title="Przyda się"
        subtitle="Pozycje uzupełniające dobrane wyłącznie na podstawie danych z bazy wiedzy."
        heading-id="product-complementary-title"
        section-key="complementary"
        :can-cart="$canCart ?? false"
        :guest="$guest ?? true"
        :login-url="$loginUrl ?? route('login')"
    />

    @if (($featuredOffers ?? null) !== null && ! $featuredOffers->isEmpty())
        <x-featured-offers-block
            :groups="$featuredOffers"
            :title="'Promowane w obszarze '.$entry->area->label()"
            heading-id="product-featured-title"
            :can-cart="$canCart ?? false"
            :guest="$guest ?? true"
            :login-url="$loginUrl ?? route('login')"
            class="mt-8"
        />
    @endif

    <x-ad-slot code="product_bottom" :area="$entry->area" class="mt-8" />
@endsection
