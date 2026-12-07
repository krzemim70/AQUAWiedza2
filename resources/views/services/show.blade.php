@extends('layouts.public')

@section('title', $seoTitle)
@section('description', $seoDescription)
@section('canonical', $canonicalUrl)
@if ($service->thumbnailUrl !== null)
    @section('image', $service->thumbnailUrl)
@endif

@push('head')
    <script type="application/ld+json">{!! \App\Domain\Seo\StructuredData::encode($jsonLd) !!}</script>
@endpush

@php
    $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
    $city = trim($service->locationCity) !== '' ? $service->locationCity : 'brak danych';
    $hasRange = $service->priceToGrosze !== null && $service->priceToGrosze > $service->priceFromGrosze;
    $travelFeeText = match (true) {
        ! $service->serviceMode->includesOnsite() => null,
        $service->travelFeeGrosze === 0 => 'W cenie usługi',
        $service->travelFeeGrosze === null => 'Wycena indywidualna',
        default => $money($service->travelFeeGrosze),
    };
    $shopUrl = route('shops.reviews.index', $service->shopId);
    $mainPhoto = $service->photos[0] ?? null;
    $extraPhotos = array_slice($service->photos, 1);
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

    <div class="grid items-start gap-8 lg:grid-cols-12 lg:gap-12">
        <div class="min-w-0 space-y-8 lg:col-span-7">
            <figure class="m-0">
                @if ($mainPhoto !== null)
                    <img
                        src="{{ $mainPhoto->url }}"
                        alt="{{ $mainPhoto->altText }}"
                        width="800"
                        height="600"
                        fetchpriority="high"
                        decoding="async"
                        class="aspect-[4/3] w-full rounded-lg border border-line bg-tint object-cover"
                    >
                @else
                    <div class="flex aspect-[4/3] w-full flex-col items-center justify-center gap-2 rounded-lg border border-line bg-tint p-6 text-center text-sm text-muted">
                        <x-heroicon-o-photo class="h-8 w-8 opacity-60" aria-hidden="true" />
                        <span>Brak zdjęć realizacji</span>
                    </div>
                @endif
            </figure>

            @if ($extraPhotos !== [])
                <ul class="m-0 grid list-none grid-cols-2 gap-3 p-0 sm:grid-cols-3" aria-label="Pozostałe zdjęcia usługi">
                    @foreach ($extraPhotos as $photo)
                        <li>
                            <img
                                src="{{ $photo->url }}"
                                alt="{{ $photo->altText }}"
                                width="400"
                                height="300"
                                loading="lazy"
                                decoding="async"
                                class="aspect-[4/3] w-full rounded-lg border border-line bg-tint object-cover"
                            >
                        </li>
                    @endforeach
                </ul>
            @endif

            <section aria-labelledby="service-description-heading">
                <h2 id="service-description-heading">Opis usługi</h2>
                <div class="max-w-prose whitespace-pre-line text-base leading-relaxed text-text-2">{{ $service->description }}</div>
            </section>
        </div>

        <div class="min-w-0 space-y-6 lg:sticky lg:top-24 lg:col-span-5">
            <div>
                <a href="{{ route('services.category', $service->categorySlug) }}" class="eyebrow inline-flex min-h-11 items-center underline underline-offset-4 hover:no-underline">
                    {{ $service->categoryName }}
                </a>
                <h1 class="wrap-break-word">{{ $service->title }}</h1>
            </div>

            <x-card class="space-y-4">
                <div>
                    <p class="!mb-1 text-sm text-muted">Cena orientacyjna</p>
                    <p class="!mb-0 text-2xl font-semibold text-ink tabular-nums">
                        od {{ $money($service->priceFromGrosze) }}
                        @if ($hasRange)
                            <span class="text-base font-normal text-text-2">do {{ $money($service->priceToGrosze) }}</span>
                        @endif
                        <span class="text-base font-normal text-muted">/ {{ $service->priceUnit->unitSuffix() }}</span>
                    </p>
                </div>

                <dl class="!my-0 border-t border-line pt-4">
                    <div>
                        <dt>Obszar realizacji</dt>
                        <dd class="tabular-nums">{{ $service->areaSummary() }}</dd>
                    </div>
                    <div>
                        <dt>Tryb realizacji</dt>
                        <dd>{{ $service->serviceMode->label() }}</dd>
                    </div>
                    @if ($travelFeeText !== null)
                        <div>
                            <dt>Opłata za dojazd</dt>
                            <dd class="tabular-nums">{{ $travelFeeText }}</dd>
                        </div>
                    @endif
                    <div>
                        <dt>Czas realizacji</dt>
                        <dd>{{ filled($service->leadTimeLabel) ? $service->leadTimeLabel : 'brak danych' }}</dd>
                    </div>
                    <div>
                        <dt>Lokalizacja</dt>
                        <dd class="wrap-break-word">
                            {{ $city }}@if (! $service->hideStreetAddress && filled($service->locationAddress)), {{ $service->locationAddress }}@endif
                        </dd>
                    </div>
                </dl>

                @if (! $isOwnShop)
                    <div class="pt-2">
                        <x-button variant="secondary" href="#formularz-zamowienia" class="w-full">
                            Przejdź do formularza zamówienia
                        </x-button>
                    </div>
                @endif
            </x-card>

            <x-card class="space-y-3">
                <h2 class="!mb-0 text-lg">Usługodawca</h2>
                <p class="!mb-0">
                    <a href="{{ $shopUrl }}" class="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4 hover:text-aqua">
                        {{ $service->shopName }}
                    </a>
                </p>
                <p class="!mb-0 text-sm text-muted">Miasto: {{ $city }}</p>

                <x-shop-rating
                    :average="$service->shopRatingAvg"
                    :count="$service->shopRatingCount"
                    :shop-id="$service->shopId"
                    :shop-name="$service->shopName"
                />

                <details class="border-t border-line pt-3 text-sm">
                    <summary class="min-h-11 cursor-pointer py-2 font-semibold text-ink">Dane firmy</summary>
                    <div class="space-y-2 pb-2 text-text-2">
                        <p class="!mb-0">Usługodawca jest przedsiębiorcą.</p>
                        <dl class="!my-2">
                            <div>
                                <dt>NIP</dt>
                                <dd class="tabular-nums">{{ $service->shopNip !== '' ? $service->shopNip : 'brak danych' }}</dd>
                            </div>
                            <div>
                                <dt>Adres</dt>
                                <dd class="wrap-break-word">{{ filled($service->shopAddress) ? $service->shopAddress : 'brak danych' }}</dd>
                            </div>
                            <div>
                                <dt>Telefon</dt>
                                <dd>
                                    @php($phone = $service->locationPhone ?: $service->shopContactPhone)
                                    @if (filled($phone))
                                        <a href="tel:{{ preg_replace('/\s+/', '', (string) $phone) }}" class="inline-flex min-h-11 items-center underline">{{ $phone }}</a>
                                    @else
                                        brak danych
                                    @endif
                                </dd>
                            </div>
                            <div>
                                <dt>E-mail</dt>
                                <dd class="wrap-break-word">
                                    @if (filled($service->shopContactEmail))
                                        <a href="mailto:{{ $service->shopContactEmail }}" class="inline-flex min-h-11 items-center underline">{{ $service->shopContactEmail }}</a>
                                    @else
                                        brak danych
                                    @endif
                                </dd>
                            </div>
                        </dl>
                    </div>
                </details>
            </x-card>
        </div>
    </div>

    <section id="formularz-zamowienia" class="mt-12 max-w-3xl scroll-mt-24" aria-labelledby="service-request-heading">
        <x-card>
            <h2 id="service-request-heading">Zamów usługę</h2>
            <p class="text-muted">Wyślij zgłoszenie bezpośrednio do firmy {{ $service->shopName }}.</p>

            @include('services._request-form', [
                'offerId' => $service->id,
                'shopName' => $service->shopName,
                'formToken' => $formToken,
                'guestEnabled' => $guestEnabled,
                'isOwnShop' => $isOwnShop,
            ])
        </x-card>
    </section>

    @if ($similarServices !== [])
        <section class="mt-12 border-t border-line pt-8" aria-labelledby="similar-services-heading">
            <div class="mb-6 flex flex-wrap items-baseline justify-between gap-4">
                <h2 id="similar-services-heading" class="!mb-0">Podobne usługi w kategorii {{ $service->categoryName }}</h2>
                <a href="{{ route('services.category', $service->categorySlug) }}" class="inline-flex min-h-11 items-center gap-1 text-sm font-medium text-aqua underline underline-offset-4 hover:no-underline">
                    Wszystkie w kategorii
                    <x-heroicon-o-arrow-right class="icon" aria-hidden="true" />
                </a>
            </div>
            <ul class="offer-card-grid">
                @foreach ($similarServices as $similar)
                    <x-offer-card :service="$similar" />
                @endforeach
            </ul>
        </section>
    @endif
@endsection
