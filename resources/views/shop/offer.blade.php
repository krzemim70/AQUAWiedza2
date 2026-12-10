@extends('layouts.public')

@section('title', $seoTitle)
@section('description', $metaDescription)
@section('canonical', $canonicalUrl)
@section('og_type', 'product')
@if ($mainPhoto !== null)
    @section('image', $mainPhoto['url'])
    @if ($photoDimensions !== null)
        @section('image_width', (string) $photoDimensions['width'])
        @section('image_height', (string) $photoDimensions['height'])
    @endif
@endif

@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode($jsonLd) !!}</script>
@endpush

@php
    $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
    $nb = "\u{00A0}";
    $available = $offer->freeQty > 0;
    $city = trim($offer->locationCity) !== '' ? $offer->locationCity : 'brak danych';
    $locationName = trim($offer->locationName) !== '' ? $offer->locationName : 'Placówka';
    $locationAddress = $location !== null ? $location->address : (trim($offer->locationAddress) !== '' ? $offer->locationAddress : null);
    $openingHours = $location?->openingHours;
    $shippingMethods = $offer->offersShipping() && $location !== null ? $location->shippingMethods : [];
    $validToLabel = \Illuminate\Support\Carbon::instance($offer->validTo)
        ->timezone((string) config('app.display_timezone'))
        ->format('d.m.Y');
    $eyebrowLabel = $subcategory['name'] ?? $department['name'] ?? $entry->area->label();
    $eyebrowUrl = match (true) {
        $department !== null && $subcategory !== null => route('shop.subcategory', [$department['slug'], $subcategory['slug']]),
        $department !== null => route('shop.department', $department['slug']),
        default => route('shop.index'),
    };
@endphp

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

    @include('auth._messages')

    <div class="grid items-start gap-8 lg:grid-cols-12 lg:gap-12">
        <div class="min-w-0 space-y-8 lg:col-span-7">
            <figure class="m-0">
                @if ($mainPhoto !== null)
                    <img
                        src="{{ $mainPhoto['url'] }}"
                        alt="{{ $entry->name }}"
                        width="{{ $photoDimensions['width'] ?? 800 }}"
                        height="{{ $photoDimensions['height'] ?? 600 }}"
                        fetchpriority="high"
                        decoding="async"
                        class="aspect-[4/3] w-full rounded-lg border border-line bg-tint object-contain"
                    >
                    @php
                        $fallbackCaption = ($mainPhotoIsFallback ?? false) ? $entry->area->fallbackPhotoCaption() : null;
                        $leadCaption = $fallbackCaption ?? (($mainPhoto['is_test'] ?? false) ? 'Zdjęcie poglądowe' : null);
                        $hasAttribution = ($mainPhoto['shop_name'] ?? null) || $mainPhoto['author'] || $mainPhoto['licence'];
                    @endphp
                    @if ($leadCaption !== null || $hasAttribution)
                        <figcaption class="mt-2 text-sm text-muted" data-offer-photo-caption>
                            @if ($leadCaption !== null) {{ $leadCaption }} @endif
                            @if ($leadCaption !== null && $hasAttribution) · @endif
                            @if ($mainPhoto['shop_name'] ?? null)
                                Zdjęcie: {{ $mainPhoto['shop_name'] }}
                                @if ($mainPhoto['author'] && $mainPhoto['author'] !== $mainPhoto['shop_name']) · Autor zdjęcia: {{ $mainPhoto['author'] }} @endif
                                @if ($mainPhoto['licence']) · Licencja: {{ $mainPhoto['licence'] }} @endif
                            @else
                                @if ($mainPhoto['author']) Autor zdjęcia: {{ $mainPhoto['author'] }} @endif
                                @if ($mainPhoto['author'] && $mainPhoto['licence']) · @endif
                                @if ($mainPhoto['licence']) Licencja: {{ $mainPhoto['licence'] }} @endif
                            @endif
                        </figcaption>
                    @endif
                    @if (($mainPhoto['is_shop'] ?? false) && isset($mainPhoto['id']))
                        @if (session('photo_report_status'))
                            <x-alert type="success" role="status" class="mt-3">{{ session('photo_report_status') }}</x-alert>
                        @endif
                        <details class="mt-3" @if ($errors->photoReport->any() || old('_photo_report')) open @endif>
                            <summary class="inline-flex min-h-11 cursor-pointer items-center text-sm font-semibold text-aqua-700 underline underline-offset-4">
                                Zgłoś błędne zdjęcie
                            </summary>
                            <form method="POST" action="{{ route('catalog.photo.report', [$entry->area->value, $entry->id, $mainPhoto['id']]) }}" class="mt-3 rounded-lg border border-line bg-tint p-4">
                                @csrf
                                <input type="hidden" name="_photo_report" value="1">
                                @if ($errors->photoReport->any())
                                    <x-alert type="error" role="alert">{{ $errors->photoReport->first() }}</x-alert>
                                @endif
                                <div class="field">
                                    <label for="offer-photo-report-reason-{{ $mainPhoto['id'] }}">Powód zgłoszenia</label>
                                    <select id="offer-photo-report-reason-{{ $mainPhoto['id'] }}" name="reason" required
                                        @if ($errors->photoReport->has('reason')) aria-invalid="true" @endif>
                                        @foreach (\App\Domain\KnowledgeBase\Models\PhotoReportReason::options() as $reasonKey => $reasonLabel)
                                            <option value="{{ $reasonKey }}" @selected(old('reason') === $reasonKey)>{{ $reasonLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="offer-photo-report-description-{{ $mainPhoto['id'] }}">Opis (opcjonalny)</label>
                                    <textarea id="offer-photo-report-description-{{ $mainPhoto['id'] }}" name="description" rows="3" maxlength="1000"
                                        @if ($errors->photoReport->has('description')) aria-invalid="true" @endif>{{ old('description') }}</textarea>
                                </div>
                                <x-button type="submit" variant="secondary">Wyślij zgłoszenie</x-button>
                            </form>
                        </details>
                    @endif
                @else
                    <div class="flex aspect-[4/3] w-full flex-col items-center justify-center gap-2 rounded-lg border border-line bg-tint p-6 text-center text-sm text-muted">
                        <x-heroicon-o-photo class="h-8 w-8 opacity-60" aria-hidden="true" />
                        <span>Zdjęcie w przygotowaniu</span>
                    </div>
                @endif
            </figure>

            @if ($extraPhotos !== [])
                <ul class="m-0 grid list-none grid-cols-2 gap-3 p-0 sm:grid-cols-3" aria-label="Pozostałe zdjęcia produktu">
                    @foreach ($extraPhotos as $extraPhoto)
                        <li>
                            <figure class="m-0">
                                <img
                                    src="{{ $extraPhoto['url'] }}"
                                    alt="{{ $entry->name }}"
                                    width="400"
                                    height="300"
                                    loading="lazy"
                                    decoding="async"
                                    class="aspect-[4/3] w-full rounded-lg border border-line bg-tint object-contain"
                                >
                                @if (($extraPhoto['shop_name'] ?? null) || $extraPhoto['author'] || $extraPhoto['licence'])
                                    <figcaption class="mt-1 text-xs text-muted">
                                        @if ($extraPhoto['shop_name'] ?? null)
                                            Zdjęcie: {{ $extraPhoto['shop_name'] }}
                                        @elseif ($extraPhoto['author'])
                                            Autor: {{ $extraPhoto['author'] }}
                                        @endif
                                        @if ($extraPhoto['licence']) · {{ $extraPhoto['licence'] }} @endif
                                    </figcaption>
                                @endif
                            </figure>
                        </li>
                    @endforeach
                </ul>
            @endif

            <x-card class="min-w-0 space-y-4">
                <div class="flex flex-wrap items-baseline justify-between gap-3">
                    <h2 class="!mb-0">Skrót parametrów</h2>
                    <a href="{{ $catalogUrl }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-medium text-aqua underline underline-offset-4 hover:no-underline">
                        Pełna karta w bazie wiedzy
                        <x-heroicon-o-arrow-right class="icon" aria-hidden="true" />
                    </a>
                </div>

                @if ($parameters !== [])
                    <dl class="!my-0">
                        @foreach ($parameters as $label => $value)
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd class="wrap-break-word">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @else
                    <p class="!mb-0 text-sm text-muted">Parametry: brak danych.</p>
                @endif

                @if ($preview !== '')
                    <p class="!mb-0 max-w-prose border-t border-line pt-4 text-sm leading-relaxed text-text-2">{{ $preview }}</p>
                @endif
            </x-card>
        </div>

        <div class="min-w-0 space-y-6 lg:sticky lg:top-24 lg:col-span-5">
            <div class="space-y-2">
                <a href="{{ $eyebrowUrl }}" class="eyebrow inline-flex min-h-11 items-center underline underline-offset-4 hover:no-underline">
                    {{ $eyebrowLabel }}
                </a>
                <h1 class="!mb-0 wrap-break-word">{{ $entry->name }}</h1>
                @if ($entry->nameLatin)
                    <p class="latin-name !mb-0 text-base" lang="la">{{ $entry->nameLatin }}</p>
                @endif
                @if ($offer->variant !== '')
                    <p class="!mb-0 text-sm text-text-2">Wariant: {{ $offer->variant }}</p>
                @endif

                <div class="pt-1">
                    @if (! $available)
                        <span class="offer-status-badge offer-status-badge-unavailable">
                            <x-heroicon-o-x-circle class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span>Niedostępna</span>
                        </span>
                    @elseif ($offer->inStock)
                        <span class="offer-status-badge offer-status-badge-instock">
                            <x-heroicon-o-check-circle class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span>Na stanie</span>
                        </span>
                    @else
                        <span class="offer-status-badge offer-status-badge-confirm">
                            <x-heroicon-o-clock class="h-4 w-4 shrink-0" aria-hidden="true" />
                            <span>Do potwierdzenia</span>
                        </span>
                    @endif
                </div>
            </div>

            <x-card class="space-y-4">
                <div class="offer-detail-price">
                    <x-offer-price :offer="$offer" />
                </div>

                <p class="!mb-0 text-sm font-medium text-text-2 tabular-nums" data-offer-delivery-summary>
                    {{ $offer->deliveryFromLabel() }}
                </p>

                @if (! $available)
                    <x-alert type="info">Ta oferta jest obecnie niedostępna w tym sklepie.</x-alert>
                @elseif ($isOwnShop)
                    <x-alert type="info">To oferta Twojego sklepu. Nie możesz dodać własnej oferty do koszyka.</x-alert>
                @elseif ($canCart)
                    <form method="POST" action="{{ route('cart.add') }}" data-cart-add-form class="space-y-3">
                        @csrf
                        <input type="hidden" name="offer_id" value="{{ $offer->id }}">
                        <div class="flex flex-wrap items-end gap-3">
                            <div class="w-28">
                                <label for="offer-qty">Ilość</label>
                                <input
                                    id="offer-qty"
                                    type="number"
                                    name="qty"
                                    value="{{ $qtyMin }}"
                                    min="{{ $qtyMin }}"
                                    max="{{ $maxQty }}"
                                    inputmode="numeric"
                                    required
                                    class="tabular-nums"
                                >
                            </div>
                            <div class="min-w-44 flex-1">
                                <x-button
                                    type="submit"
                                    variant="primary"
                                    size="lg"
                                    class="w-full"
                                    :aria-label="'Dodaj do koszyka: '.$entry->name.', '.$offer->shopName"
                                >
                                    <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                                    Dodaj do koszyka
                                </x-button>
                            </div>
                        </div>
                    </form>
                @elseif ($guest)
                    <div class="space-y-2">
                        <x-button
                            variant="primary"
                            size="lg"
                            :href="$loginUrl"
                            class="w-full"
                            :aria-label="'Dodaj do koszyka: '.$entry->name.', '.$offer->shopName.', wymaga logowania'"
                        >
                            <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                            Dodaj do koszyka
                        </x-button>
                        <p class="!mb-0 text-xs text-muted">Dodanie do koszyka wymaga zalogowania na konto Aikwarium.</p>
                    </div>
                @endif

                <ul class="m-0 list-none space-y-2 border-t border-line px-0 pb-0 pt-4 text-sm text-text-2">
                    @if ($offer->hasPickupData())
                        <li class="flex items-start gap-2">
                            <x-heroicon-o-building-storefront class="mt-0.5 h-5 w-5 shrink-0 text-aqua-700" aria-hidden="true" />
                            <span>
                                Odbiór osobisty (bezpłatnie): {{ $locationName }}, {{ $city }}@if ($locationAddress !== null), {{ $locationAddress }}@endif
                                @if ($openingHours !== null)
                                    <span class="block text-xs text-muted">Godziny otwarcia: {{ $openingHours }}</span>
                                @endif
                            </span>
                        </li>
                    @endif
                    @if ($offer->offersDelivery() && $offer->deliveryRadiusKm !== null)
                        <li class="flex items-start gap-2 tabular-nums">
                            <x-heroicon-o-truck class="mt-0.5 h-5 w-5 shrink-0 text-aqua-700" aria-hidden="true" />
                            <span>
                                Dowóz lokalny do {{ $offer->deliveryRadiusKm }}{{ $nb }}km od {{ $city }}:
                                @if ($offer->deliveryFeeGrosze === 0)
                                    darmowy
                                @else
                                    {{ $money($offer->deliveryFeeGrosze) }}@if ($offer->deliveryFreeFromGrosze !== null && $offer->deliveryFreeFromGrosze > 0) · Darmowy od {{ $money($offer->deliveryFreeFromGrosze) }}@endif
                                @endif
                            </span>
                        </li>
                    @endif
                    @foreach ($shippingMethods as $method)
                        <li class="flex items-start gap-2 tabular-nums">
                            <x-heroicon-o-truck class="mt-0.5 h-5 w-5 shrink-0 text-aqua-700" aria-hidden="true" />
                            <span>
                                Wysyłka ({{ $method->name }}):
                                @if ($method->feeGrosze === 0)
                                    darmowa
                                @else
                                    {{ $money($method->feeGrosze) }}@if ($method->freeFromGrosze !== null && $method->freeFromGrosze > 0) · Darmowa od {{ $money($method->freeFromGrosze) }}@endif
                                @endif
                            </span>
                        </li>
                    @endforeach
                    @if (! $offer->hasPickupData() && ! ($offer->offersDelivery() && $offer->deliveryRadiusKm !== null) && $shippingMethods === [])
                        <li>Dostawa: brak danych</li>
                    @endif
                </ul>

                <dl class="!my-0 border-t border-line pt-4 text-sm">
                    <div>
                        <dt>Ważność oferty</dt>
                        <dd class="tabular-nums">do {{ $validToLabel }}</dd>
                    </div>
                    @if (filled($offer->ean))
                        <div>
                            <dt>Kod EAN</dt>
                            <dd class="tabular-nums">{{ $offer->ean }}</dd>
                        </div>
                    @endif
                </dl>

                <div class="border-t border-line pt-4">
                    <x-button variant="secondary" :href="$catalogUrl" class="w-full">
                        Porównaj wszystkie sklepy
                    </x-button>
                </div>
            </x-card>

            <x-card class="space-y-3">
                <h2 class="!mb-0 text-lg">Sprzedawca</h2>
                <p class="!mb-0">
                    <a href="{{ $shopUrl }}" class="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4 hover:text-aqua">
                        {{ $offer->shopName }}
                    </a>
                </p>
                <p class="!mb-0 text-sm text-muted">Miasto: {{ $city }}</p>

                <x-shop-rating
                    :average="$offer->shopRatingAvg"
                    :count="$offer->shopRatingCount"
                    :shop-id="$offer->shopId"
                    :shop-slug="$offer->shopSlug"
                    :shop-name="$offer->shopName"
                />

                <x-seller-omnibus-card :offer="$offer" :open="true" :framed="false" class="!mt-0" />
            </x-card>
        </div>
    </div>

    <x-recommendation-section
        :items="$similarCards"
        title="Podobne"
        subtitle="Pozycje z tego samego obszaru o zgodnych parametrach w bazie wiedzy."
        heading-id="offer-similar-title"
        section-key="similar"
        :can-cart="$canCart"
        :guest="$guest"
        :login-url="$loginUrl"
    />

    <x-recommendation-section
        :items="$complementaryCards"
        title="Przyda się"
        subtitle="Pozycje uzupełniające dobrane wyłącznie na podstawie danych z bazy wiedzy."
        heading-id="offer-complementary-title"
        section-key="complementary"
        :can-cart="$canCart"
        :guest="$guest"
        :login-url="$loginUrl"
    />

    <x-ad-slot code="offer_bottom" :area="$entry->area" class="mt-8" />

    @if (! $featuredOffers->isEmpty())
        <x-featured-offers-block
            :groups="$featuredOffers"
            :title="'Promowane w obszarze '.$entry->area->label()"
            heading-id="offer-featured-title"
            :can-cart="$canCart"
            :guest="$guest"
            :login-url="$loginUrl"
            class="mt-8"
        />
    @endif

    @if ($moreFromShop !== [])
        <section class="mt-8 border-t border-line pt-8" aria-labelledby="offer-more-from-shop-title" data-more-from-shop>
            <div class="mb-4 flex flex-wrap items-baseline justify-between gap-4">
                <h2 id="offer-more-from-shop-title" class="!mb-0">Więcej z tego sklepu</h2>
                <a href="{{ $shopUrl }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-medium text-aqua underline underline-offset-4 hover:no-underline">
                    Wszystkie oferty sklepu {{ $offer->shopName }}
                    <x-heroicon-o-arrow-right class="icon" aria-hidden="true" />
                </a>
            </div>
            <ul class="offer-card-grid">
                @foreach ($moreFromShop as $card)
                    <x-offer-card
                        :offer="$card->offer"
                        :name="$card->recordName"
                        :thumbnail-url="$card->thumbnailUrl"
                        :thumbnail-is-fallback="$card->thumbnailIsFallback"
                        :can-cart="$canCart"
                        :guest="$guest"
                        :login-url="$loginUrl"
                        heading-tag="h3"
                    />
                @endforeach
            </ul>
        </section>
    @endif
@endsection
