@extends('layouts.public')

@section('title', 'Koszyk | Aikwarium')

@section('content')
    @php
        $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $nb = "\u{00A0}";
    @endphp
    <h1>Koszyk</h1>

    @if (session('status'))
        <x-alert role="status" aria-live="polite">{{ session('status') }}</x-alert>
    @endif
    @if (is_array(session('reorder_notices')) && session('reorder_notices') !== [])
        <x-alert type="info" role="status" aria-live="polite">
            <ul class="m-0 list-disc pl-6">
                @foreach (session('reorder_notices') as $notice)
                    <li>{{ $notice }}</li>
                @endforeach
            </ul>
        </x-alert>
    @endif
    @if ($errors->any())
        <x-alert type="error" role="alert">
            @foreach ($errors->all() as $message)
                <p>{{ $message }}</p>
            @endforeach
        </x-alert>
    @endif

    @if ($groups->isEmpty())
        <x-empty-state>
            <h2>Twój koszyk jest pusty</h2>
            <p>Ofert szukaj w Doradcy, w sekcji „Gdzie kupić”.</p>
            <x-button :href="route('advisor.tank')">Przejdź do doradcy</x-button>
        </x-empty-state>
    @else
        @foreach ($groups as $lines)
            @php
                $first = $lines->first();
                $meta = $shopMeta[$first->shopId] ?? ['mode' => 'to_confirm', 'inStock' => false, 'mixed' => false, 'canOnline' => false, 'canAtPickup' => true, 'defaultPaymentMode' => 'at_pickup'];
                $seller = $sellers[$first->shopId] ?? null;
                $rating = $lines->first(fn ($line) => $line->shopRating !== null)?->shopRating;
            @endphp
            <x-card class="cart-shop mb-6">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="!mb-0">{{ $first->shopName }}</h2>
                    @if ($meta['inStock'])
                        <span class="inline-flex items-center rounded-md border border-aqua bg-aqua-50 px-3 py-1 text-xs font-medium text-ink">
                            Na stanie: odbiór {{ $first->locationName }}
                        </span>
                    @elseif ($meta['mixed'])
                        <span class="inline-flex items-center rounded-md border border-line bg-tint px-3 py-1 text-xs font-medium text-ink">
                            Mieszane tryby realizacji
                        </span>
                    @else
                        <span class="inline-flex items-center rounded-md border border-line bg-tint px-3 py-1 text-xs font-medium text-ink">
                            Dostępność do potwierdzenia
                        </span>
                    @endif
                </div>
                @if ($rating !== null)
                    <x-shop-rating :average="$rating->average" :count="$rating->count"
                        :shop-id="$first->shopId" :shop-name="$first->shopName" />
                @endif
                @if ($meta['offersDelivery'] ?? false)
                    <p>
                        Odbiór osobisty: <strong class="font-semibold">{{ $first->locationName }}</strong>, {{ $first->locationAddress }}
                        · <strong class="font-semibold">Dowóz do {{ $meta['deliveryRadiusKm'] }}{{ $nb }}km od {{ $meta['locationCity'] }}</strong>
                        @if ($meta['deliveryFeeGrosze'] === 0)
                            (darmowy dowóz)
                        @elseif ($meta['effectiveDeliveryFeeGrosze'] === 0 && $meta['deliveryFreeFromGrosze'] !== null)
                            (darmowy dowóz od <span class="tabular-nums">{{ $money($meta['deliveryFreeFromGrosze']) }}</span>)
                        @else
                            (opłata: <span class="tabular-nums">{{ $money($meta['deliveryFeeGrosze']) }}</span>@if ($meta['deliveryFreeFromGrosze'] !== null), darmowy od <span class="tabular-nums">{{ $money($meta['deliveryFreeFromGrosze']) }}</span>@endif)
                        @endif
                    </p>
                @else
                    <p>Odbiór osobisty w sklepie (brak dowozu): <strong class="font-semibold">{{ $first->locationName }}</strong>, {{ $first->locationAddress }}</p>
                @endif
                @if ($meta['offersShipping'] ?? false)
                    <p class="text-sm text-text-2">
                        <strong class="font-semibold text-ink">Wysyłka kurierska dostępna:</strong>
                        @foreach ($meta['shippingOptions'] as $opt)
                            {{ $opt['name'] }} (<span class="tabular-nums">{{ $opt['effectiveFeeGrosze'] === 0 ? 'darmowa' : $money($opt['effectiveFeeGrosze']) }}</span>@if ($opt['freeFromGrosze'] !== null && $opt['effectiveFeeGrosze'] > 0), darmowa od <span class="tabular-nums">{{ $money($opt['freeFromGrosze']) }}</span>@endif)@if (! $loop->last), @endif
                        @endforeach
                    </p>
                @elseif (($meta['locationHasShipping'] ?? false) && ! ($meta['allShippable'] ?? true))
                    <x-alert type="info" role="status">
                        Wysyłka kurierska niedostępna dla tego sklepu. Pozycje blokujące wysyłkę: {{ implode(', ', $meta['nonShippableItems'] ?? []) }}.
                    </x-alert>
                @endif
                @if ($meta['mixed'])
                    <x-alert type="error" role="alert">
                        W tym sklepie masz jednocześnie oferty „Na stanie” oraz „Do potwierdzenia”. Złóż je jako osobne zamówienia (usuń chwilowo pozycje jednego rodzaju).
                    </x-alert>
                @endif
                <x-seller-omnibus-card :seller="$seller" :name="$first->shopName" :open="true" :framed="false" class="mb-4" />
                <div class="table-scroll">
                    <table>
                        <caption class="sr-only">Pozycje w koszyku w sklepie {{ $first->shopName }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">Pozycja</th>
                                <th scope="col" class="text-right">Cena</th>
                                <th scope="col">Ilość</th>
                                <th scope="col" class="text-right">Razem</th>
                                <th scope="col"><span class="sr-only">Akcje</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $line)
                                <tr>
                                    <td>
                                        {{ $line->name }}@if ($line->variant !== '') ({{ $line->variant }})@endif
                                        <br>
                                        <small>{{ $line->inStock ? 'Na stanie: Kup i zapłać' : 'Dostępność do potwierdzenia' }}</small>
                                        @if ($line->issue)
                                            <br><small role="alert">{{ $line->issue }}</small>
                                        @endif
                                    </td>
                                    <td class="text-right tabular-nums">
                                        @if ($line->offer)<x-offer-price :offer="$line->offer" :strong="false" />@else{{ $money($line->priceGrosze) }}@endif
                                    </td>
                                    <td>
                                        <form method="POST" action="{{ route('cart.update', $line->offerId) }}">
                                            @csrf @method('PATCH')
                                            <input type="number" name="qty" value="{{ $line->qty }}" min="0" aria-label="Ilość: {{ $line->name }}">
                                            <small>dostępna ilość: {{ $line->freeQty }}</small>
                                            <x-button variant="secondary" :aria-label="'Zmień ilość: '.$line->name">Zmień ilość</x-button>
                                        </form>
                                    </td>
                                    <td class="text-right tabular-nums">{{ $money($line->total()) }}</td>
                                    <td>
                                        <form method="POST" action="{{ route('cart.remove', $line->offerId) }}">
                                            @csrf @method('DELETE')
                                            <x-button variant="secondary" :aria-label="'Usuń z koszyka: '.$line->name">Usuń z koszyka</x-button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-4 mb-0"><strong class="font-semibold tabular-nums">Suma w sklepie: {{ $money($lines->sum(fn ($l) => $l->total())) }}</strong></p>
                @php
                    $upsell = $shopSuggestions[$first->shopId] ?? null;
                @endphp
                @if ($upsell !== null && $upsell->enabled && (($upsell->offersDelivery && $upsell->freeDeliveryThresholdGrosze !== null) || $upsell->suggestions !== []))
                    <div class="cart-upsell mt-6 border-t border-line pt-4" data-cart-upsell-shop="{{ $first->shopId }}">
                        @if ($upsell->offersDelivery && $upsell->freeDeliveryThresholdGrosze !== null)
                            @php
                                $progressPct = min(100, (int) round(($upsell->subtotalGrosze / $upsell->freeDeliveryThresholdGrosze) * 100));
                            @endphp
                            <div @class(['cart-upsell-delivery mb-4', 'is-reached' => $upsell->freeDeliveryReached])>
                                <p class="!mb-1 text-sm font-semibold text-ink tabular-nums">
                                    @if ($upsell->freeDeliveryReached)
                                        Masz darmową dostawę{{ $upsell->freeDeliveryLabel !== null ? ' ('.$upsell->freeDeliveryLabel.')' : '' }}
                                    @else
                                        Do darmowej dostawy brakuje Ci {{ $money($upsell->missingGrosze) }}{{ $upsell->freeDeliveryLabel !== null ? ' ('.$upsell->freeDeliveryLabel.')' : '' }}
                                    @endif
                                </p>
                                <div
                                    class="progress !my-2 !max-w-md"
                                    role="progressbar"
                                    aria-valuemin="0"
                                    aria-valuemax="100"
                                    aria-valuenow="{{ $progressPct }}"
                                    aria-label="Postęp do darmowej dostawy w sklepie {{ $first->shopName }}"
                                >
                                    <span style="width: {{ $progressPct }}%"></span>
                                </div>
                                <p class="!mb-0 text-xs text-muted tabular-nums">
                                    Suma w tej placówce: {{ $money($upsell->subtotalGrosze) }} z {{ $money($upsell->freeDeliveryThresholdGrosze) }}
                                </p>
                            </div>
                        @endif

                        @if ($upsell->suggestions !== [])
                            <h3 class="!mb-3 text-base font-semibold text-ink">
                                {{ $upsell->offersDelivery && $upsell->freeDeliveryThresholdGrosze !== null && ! $upsell->freeDeliveryReached ? 'Dobierz do darmowej dostawy z tej placówki' : 'Inne oferty z tej samej placówki' }}
                            </h3>
                            <ul class="m-0 grid list-none gap-4 p-0 sm:grid-cols-2 lg:grid-cols-4">
                                @foreach ($upsell->suggestions as $suggestion)
                                    @php
                                        $suggestionUrl = route('catalog.show', [$suggestion->area->value, $suggestion->offer->legacyId]);
                                    @endphp
                                    <li class="cart-upsell-card">
                                        @if ($suggestion->thumbnailUrl !== null)
                                            <a href="{{ $suggestionUrl }}" class="cart-upsell-thumb-link" tabindex="-1" aria-hidden="true">
                                                <img
                                                    src="{{ $suggestion->thumbnailUrl }}"
                                                    alt=""
                                                    width="64"
                                                    height="64"
                                                    loading="lazy"
                                                    decoding="async"
                                                    class="cart-upsell-thumb"
                                                >
                                            </a>
                                        @endif
                                        <div class="min-w-0 flex-1 space-y-1">
                                            <a href="{{ $suggestionUrl }}" class="block font-semibold text-ink hover:text-aqua">
                                                {{ $suggestion->recordName }}
                                            </a>
                                            @if ($suggestion->offer->variant !== '')
                                                <p class="!mb-0 text-xs text-text-2">{{ $suggestion->offer->variant }}</p>
                                            @endif
                                            @if ($suggestion->offer->inStock)
                                                <span class="inline-flex items-center rounded-md border border-success-border bg-success-bg px-2 py-0.5 text-xs font-medium text-success">Na stanie</span>
                                            @endif
                                            <div class="pt-1 text-sm tabular-nums">
                                                <x-offer-price :offer="$suggestion->offer" />
                                            </div>
                                        </div>
                                        <form method="POST" action="{{ route('cart.add') }}" class="mt-3">
                                            @csrf
                                            <input type="hidden" name="offer_id" value="{{ $suggestion->offer->id }}">
                                            <input type="hidden" name="qty" value="1">
                                            <x-button
                                                type="submit"
                                                variant="secondary"
                                                class="w-full"
                                                :aria-label="'Dodaj do koszyka: '.$suggestion->recordName.', '.$first->shopName"
                                            >
                                                Dodaj do koszyka
                                            </x-button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif
            </x-card>
        @endforeach

        <p><strong class="font-semibold tabular-nums">Razem: {{ $money($total) }}</strong></p>

        @if ($priceChanged)
            <form method="POST" action="{{ route('cart.prices') }}" class="mb-6">
                @csrf
                <x-button variant="secondary">Zaakceptuj aktualne ceny</x-button>
            </form>
        @endif

        @php
            $invoiceOpen = (bool) old('invoice_requested') || $errors->hasAny(['buyer_nip', 'company_name', 'company_address']);
            $orderCount = $groups->count();
            $mod100 = $orderCount % 100;
            $mod10 = $orderCount % 10;
            $isFewOrders = $orderCount !== 1 && $mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14);
            $orderNoun = $orderCount === 1 ? 'zamówienie' : ($isFewOrders ? 'zamówienia' : 'zamówień');
            $orderVerb = $isFewOrders ? 'Powstaną' : 'Powstanie';
            $hasMixedGroup = collect($shopMeta)->contains(static fn (array $m): bool => (bool) ($m['mixed'] ?? false));
            $hasLineIssues = $groups->flatten(1)->contains(static fn ($l): bool => $l->issue !== null && ! str_contains($l->issue, 'Zaakceptuj'));
            $blockReason = match (true) {
                $hasMixedGroup && $hasLineIssues => 'Nie możesz jeszcze wysłać koszyka: rozdziel oferty „Na stanie” i „Do potwierdzenia” w tym samym sklepie oraz popraw pozycje z uwagami powyżej.',
                $hasMixedGroup => 'Nie możesz jeszcze wysłać koszyka: w jednym sklepie masz jednocześnie oferty „Na stanie” i „Do potwierdzenia”. Usuń chwilowo pozycje jednego rodzaju.',
                default => 'Nie możesz jeszcze wysłać koszyka: popraw lub usuń pozycje z uwagami powyżej.',
            };
        @endphp

        <x-card>
            <h2>{{ $hasInStockGroups && ! $hasToConfirmGroups ? 'Kup i zapłać online' : 'Wyślij do sklepów' }}</h2>
            @if ($hasInStockGroups && ! $hasToConfirmGroups)
                <p>Zamówienie „Na stanie” z odbiorem osobistym: towar jest rezerwowany w magazynie sklepu natychmiast po złożeniu zamówienia, a następnie przechodzisz do płatności online (czas na opłacenie: {{ $checkoutPaymentMinutes }}{{ $nb }}min).</p>
            @elseif ($hasInStockGroups && $hasToConfirmGroups)
                <p>Koszyk zawiera zarówno oferty „Na stanie” (natychmiastowa rezerwacja i płatność online), jak i oferty „Do potwierdzenia” (decyzja sklepu przed realizacją). Dla każdego sklepu powstanie osobne zamówienie.</p>
            @else
                <p>Rezerwacja online z odbiorem osobistym: płacisz gotówką lub kartą bezpośrednio w sklepie przy odbiorze towaru (po potwierdzeniu dostępności przez sklep).</p>
                <p>{{ $orderVerb }} {{ $orderCount }} {{ $orderNoun }} (po jednym w każdym sklepie). Każdy sklep zdecyduje o swoim zamówieniu i zarezerwuje dostępne sztuki.</p>
            @endif
            <p>Każdy sklep zobaczy Twój nick ({{ auth()->user()->name }}), adres e-mail ({{ auth()->user()->email }}) i telefon podany poniżej. Adres dostawy przekazujemy wyłącznie przy wyborze dowozu lokalnego lub wysyłki kurierskiej (a dane firmy wyłącznie, gdy poprosisz o fakturę).</p>

            <form method="POST" action="{{ route('cart.submit') }}">
                @csrf
                <input type="hidden" name="key" value="{{ $key }}">

                @foreach ($groups as $lines)
                    @php
                        $first = $lines->first();
                        $meta = $shopMeta[$first->shopId];
                        $selectedFulfilment = (string) old("fulfilment_methods.{$first->shopId}", 'pickup');
                        $selectedIsShipping = str_starts_with($selectedFulfilment, 'shipping:') || $selectedFulfilment === 'shipping';
                        $selectedMode = (string) old("payment_modes.{$first->shopId}", ($selectedFulfilment === 'delivery' || $selectedIsShipping) ? 'online' : $meta['defaultPaymentMode']);
                        $selectedLocalityId = (string) old("delivery_addresses.{$first->shopId}.locality_id", '');
                        $showFulfilmentBlock = (($meta['offersDelivery'] ?? false) || ($meta['offersShipping'] ?? false) || (($meta['locationHasShipping'] ?? false) && ! ($meta['allShippable'] ?? true))) && ! $meta['mixed'];
                    @endphp
                    <div
                        class="mt-6 space-y-6 border-t border-line pt-6"
                        data-cart-shop="{{ $first->shopId }}"
                        data-offers-delivery="{{ ($meta['offersDelivery'] ?? false) ? '1' : '0' }}"
                        data-offers-shipping="{{ ($meta['offersShipping'] ?? false) ? '1' : '0' }}"
                        data-location-id="{{ $meta['locationId'] ?? $first->locationId }}"
                        data-location-lat="{{ $meta['locationLatitude'] ?? '' }}"
                        data-location-lon="{{ $meta['locationLongitude'] ?? '' }}"
                        data-delivery-radius="{{ $meta['deliveryRadiusKm'] ?? '' }}"
                        data-delivery-fee="{{ $meta['effectiveDeliveryFeeGrosze'] ?? 0 }}"
                        data-localities-url="{{ route('cart.localities') }}"
                    >
                        @if ($showFulfilmentBlock)
                            <fieldset class="space-y-3">
                                <legend class="mb-2 text-base font-semibold text-ink">
                                    Sposób realizacji: {{ $first->shopName }}
                                </legend>
                                <div class="divide-y divide-line">
                                    <label for="fulfilment-pickup-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 py-3">
                                        <input
                                            id="fulfilment-pickup-{{ $first->shopId }}"
                                            type="radio"
                                            name="fulfilment_methods[{{ $first->shopId }}]"
                                            value="pickup"
                                            class="mt-1 shrink-0"
                                            data-fulfilment-radio
                                            @checked($selectedFulfilment !== 'delivery' && ! $selectedIsShipping)
                                            required
                                        >
                                        <span>
                                            <strong class="block text-sm font-semibold text-ink tabular-nums">Odbiór osobisty ({{ $money(0) }})</strong>
                                            <span class="block text-sm text-text-2">
                                                {{ $first->locationName }}, {{ $first->locationAddress }}
                                            </span>
                                        </span>
                                    </label>

                                    @if ($meta['offersDelivery'] ?? false)
                                        <label for="fulfilment-delivery-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 py-3">
                                            <input
                                                id="fulfilment-delivery-{{ $first->shopId }}"
                                                type="radio"
                                                name="fulfilment_methods[{{ $first->shopId }}]"
                                                value="delivery"
                                                class="mt-1 shrink-0"
                                                data-fulfilment-radio
                                                @checked($selectedFulfilment === 'delivery')
                                                required
                                            >
                                            <span>
                                                <strong class="block text-sm font-semibold text-ink tabular-nums">
                                                    Dowóz lokalny do {{ $meta['deliveryRadiusKm'] }}{{ $nb }}km od {{ $meta['locationCity'] }}:
                                                    @if ($meta['effectiveDeliveryFeeGrosze'] === 0)
                                                        darmowy
                                                    @else
                                                        {{ $money($meta['effectiveDeliveryFeeGrosze']) }}
                                                    @endif
                                                </strong>
                                                <span class="block text-sm text-text-2">
                                                    @if ($meta['deliveryFeeGrosze'] === 0)
                                                        Bez opłaty za dowóz.
                                                    @elseif ($meta['effectiveDeliveryFeeGrosze'] === 0 && $meta['deliveryFreeFromGrosze'] !== null)
                                                        Twoje zamówienie przekracza próg darmowego dowozu (<span class="tabular-nums">{{ $money($meta['deliveryFreeFromGrosze']) }}</span>).
                                                    @else
                                                        Opłata za dowóz: <span class="tabular-nums">{{ $money($meta['deliveryFeeGrosze']) }}</span>.@if ($meta['deliveryFreeFromGrosze'] !== null) Darmowy dowóz od <span class="tabular-nums">{{ $money($meta['deliveryFreeFromGrosze']) }}</span>.@endif
                                                    @endif
                                                    Dowóz lokalny wymaga płatności online (bez płatności przy odbiorze).
                                                </span>
                                            </span>
                                        </label>
                                    @endif

                                    @if ($meta['offersShipping'] ?? false)
                                        @foreach ($meta['shippingOptions'] as $shippingOpt)
                                            @php
                                                $radioVal = 'shipping:'.$shippingOpt['id'];
                                            @endphp
                                            <label for="fulfilment-shipping-{{ $first->shopId }}-{{ $shippingOpt['id'] }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 py-3">
                                                <input
                                                    id="fulfilment-shipping-{{ $first->shopId }}-{{ $shippingOpt['id'] }}"
                                                    type="radio"
                                                    name="fulfilment_methods[{{ $first->shopId }}]"
                                                    value="{{ $radioVal }}"
                                                    class="mt-1 shrink-0"
                                                    data-fulfilment-radio
                                                    data-shipping-fee="{{ $shippingOpt['effectiveFeeGrosze'] }}"
                                                    @checked($selectedFulfilment === $radioVal)
                                                    required
                                                >
                                                <span>
                                                    <strong class="block text-sm font-semibold text-ink tabular-nums">
                                                        Wysyłka: {{ $shippingOpt['name'] }}:
                                                        @if ($shippingOpt['effectiveFeeGrosze'] === 0)
                                                            darmowa
                                                        @else
                                                            {{ $money($shippingOpt['effectiveFeeGrosze']) }}
                                                        @endif
                                                    </strong>
                                                    <span class="block text-sm text-text-2">
                                                        @if ($shippingOpt['feeGrosze'] === 0)
                                                            Darmowa wysyłka.
                                                        @elseif ($shippingOpt['effectiveFeeGrosze'] === 0 && $shippingOpt['freeFromGrosze'] !== null)
                                                            Twoje zamówienie przekracza próg darmowej wysyłki (<span class="tabular-nums">{{ $money($shippingOpt['freeFromGrosze']) }}</span>).
                                                        @else
                                                            Koszt wysyłki: <span class="tabular-nums">{{ $money($shippingOpt['feeGrosze']) }}</span>.@if ($shippingOpt['freeFromGrosze'] !== null) Darmowa wysyłka od <span class="tabular-nums">{{ $money($shippingOpt['freeFromGrosze']) }}</span>.@endif
                                                        @endif
                                                        Wysyłka kurierska wymaga płatności online (bez płatności przy odbiorze).
                                                    </span>
                                                </span>
                                            </label>
                                        @endforeach
                                    @endif
                                </div>

                                @if (($meta['locationHasShipping'] ?? false) && ! ($meta['allShippable'] ?? true))
                                    <x-alert type="info" role="status">
                                        Wysyłka kurierska niedostępna dla tej grupy. Pozycje blokujące wysyłkę: {{ implode(', ', $meta['nonShippableItems'] ?? []) }}.
                                    </x-alert>
                                @endif

                                @error("fulfilment_methods.{$first->shopId}")
                                    <p role="alert" class="mt-2">{{ $message }}</p>
                                @enderror
                                @error("shipping_method_ids.{$first->shopId}")
                                    <p role="alert" class="mt-2">{{ $message }}</p>
                                @enderror

                                @if ($meta['offersDelivery'] ?? false)
                                    <div class="mt-4 space-y-4 border-t border-line pt-4" data-delivery-fields>
                                        <p class="!mt-0 !mb-1 text-sm font-semibold text-ink">Adres dowozu lokalnego: {{ $first->shopName }}</p>

                                        <div class="field !m-0">
                                            <label for="delivery-locality-search-{{ $first->shopId }}">Wyszukaj miejscowość po nazwie</label>
                                            <input
                                                id="delivery-locality-search-{{ $first->shopId }}"
                                                type="search"
                                                placeholder="Wpisz nazwę miejscowości…"
                                                autocomplete="off"
                                                data-locality-search
                                            >
                                        </div>

                                        <div class="field !m-0">
                                            <label for="delivery-locality-{{ $first->shopId }}">Miejscowość dostawy</label>
                                            <select
                                                id="delivery-locality-{{ $first->shopId }}"
                                                name="delivery_addresses[{{ $first->shopId }}][locality_id]"
                                                class="min-h-11"
                                                data-locality-select
                                                @error("delivery_addresses.{$first->shopId}.locality_id") aria-invalid="true" aria-describedby="delivery-locality-error-{{ $first->shopId }}" @enderror
                                            >
                                                <option value="">Wybierz miejscowość z listy</option>
                                                @foreach ($deliveryLocalities as $locality)
                                                    <option
                                                        value="{{ $locality->id }}"
                                                        data-lat="{{ $locality->latitude }}"
                                                        data-lon="{{ $locality->longitude }}"
                                                        data-name="{{ mb_strtolower($locality->name) }}"
                                                        @selected($selectedLocalityId === (string) $locality->id)
                                                    >{{ $locality->displayLabel() }}</option>
                                                @endforeach
                                            </select>
                                            <p class="mt-1 mb-0 text-sm text-text-2" role="status" aria-live="polite" data-delivery-status></p>
                                            @error("delivery_addresses.{$first->shopId}.locality_id")
                                                <p id="delivery-locality-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        <div class="grid gap-4 sm:grid-cols-3">
                                            <div class="field !m-0 sm:col-span-2">
                                                <label for="delivery-street-{{ $first->shopId }}">Ulica i numer budynku/mieszkania</label>
                                                <input
                                                    id="delivery-street-{{ $first->shopId }}"
                                                    type="text"
                                                    name="delivery_addresses[{{ $first->shopId }}][street]"
                                                    value="{{ old("delivery_addresses.{$first->shopId}.street") }}"
                                                    maxlength="255"
                                                    autocomplete="street-address"
                                                    data-delivery-required
                                                    @error("delivery_addresses.{$first->shopId}.street") aria-invalid="true" aria-describedby="delivery-street-error-{{ $first->shopId }}" @enderror
                                                >
                                                @error("delivery_addresses.{$first->shopId}.street")
                                                    <p id="delivery-street-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>

                                            <div class="field !m-0">
                                                <label for="delivery-postal-{{ $first->shopId }}">Kod pocztowy</label>
                                                <input
                                                    id="delivery-postal-{{ $first->shopId }}"
                                                    type="text"
                                                    name="delivery_addresses[{{ $first->shopId }}][postal_code]"
                                                    value="{{ old("delivery_addresses.{$first->shopId}.postal_code") }}"
                                                    placeholder="00-000"
                                                    maxlength="16"
                                                    autocomplete="postal-code"
                                                    data-delivery-required
                                                    @error("delivery_addresses.{$first->shopId}.postal_code") aria-invalid="true" aria-describedby="delivery-postal-error-{{ $first->shopId }}" @enderror
                                                >
                                                @error("delivery_addresses.{$first->shopId}.postal_code")
                                                    <p id="delivery-postal-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        </div>
                                    </div>
                                @endif

                                @if ($meta['offersShipping'] ?? false)
                                    <div class="mt-4 space-y-4 border-t border-line pt-4" data-shipping-fields>
                                        <p class="!mt-0 !mb-1 text-sm font-semibold text-ink">Adres do wysyłki kurierskiej: {{ $first->shopName }}</p>

                                        <div class="grid gap-4 sm:grid-cols-2">
                                            <div class="field !m-0">
                                                <label for="shipping-recipient-{{ $first->shopId }}">Imię i nazwisko odbiorcy</label>
                                                <input
                                                    id="shipping-recipient-{{ $first->shopId }}"
                                                    type="text"
                                                    name="shipping_addresses[{{ $first->shopId }}][recipient_name]"
                                                    value="{{ old("shipping_addresses.{$first->shopId}.recipient_name") }}"
                                                    maxlength="120"
                                                    autocomplete="name"
                                                    data-shipping-required
                                                    @error("shipping_addresses.{$first->shopId}.recipient_name") aria-invalid="true" aria-describedby="shipping-recipient-error-{{ $first->shopId }}" @enderror
                                                >
                                                @error("shipping_addresses.{$first->shopId}.recipient_name")
                                                    <p id="shipping-recipient-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>

                                            <div class="field !m-0">
                                                <label for="shipping-phone-{{ $first->shopId }}">Telefon dla kuriera</label>
                                                <input
                                                    id="shipping-phone-{{ $first->shopId }}"
                                                    type="tel"
                                                    name="shipping_addresses[{{ $first->shopId }}][phone]"
                                                    value="{{ old("shipping_addresses.{$first->shopId}.phone") }}"
                                                    maxlength="32"
                                                    autocomplete="tel"
                                                    data-shipping-required
                                                    @error("shipping_addresses.{$first->shopId}.phone") aria-invalid="true" aria-describedby="shipping-phone-error-{{ $first->shopId }}" @enderror
                                                >
                                                @error("shipping_addresses.{$first->shopId}.phone")
                                                    <p id="shipping-phone-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        </div>

                                        <div class="field !m-0">
                                            <label for="shipping-street-{{ $first->shopId }}">Ulica i numer budynku/mieszkania</label>
                                            <input
                                                id="shipping-street-{{ $first->shopId }}"
                                                type="text"
                                                name="shipping_addresses[{{ $first->shopId }}][street]"
                                                value="{{ old("shipping_addresses.{$first->shopId}.street") }}"
                                                maxlength="255"
                                                autocomplete="street-address"
                                                data-shipping-required
                                                @error("shipping_addresses.{$first->shopId}.street") aria-invalid="true" aria-describedby="shipping-street-error-{{ $first->shopId }}" @enderror
                                            >
                                            @error("shipping_addresses.{$first->shopId}.street")
                                                <p id="shipping-street-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        <div class="grid gap-4 sm:grid-cols-3">
                                            <div class="field !m-0">
                                                <label for="shipping-postal-{{ $first->shopId }}">Kod pocztowy</label>
                                                <input
                                                    id="shipping-postal-{{ $first->shopId }}"
                                                    type="text"
                                                    name="shipping_addresses[{{ $first->shopId }}][postal_code]"
                                                    value="{{ old("shipping_addresses.{$first->shopId}.postal_code") }}"
                                                    placeholder="00-000"
                                                    maxlength="16"
                                                    autocomplete="postal-code"
                                                    data-shipping-required
                                                    @error("shipping_addresses.{$first->shopId}.postal_code") aria-invalid="true" aria-describedby="shipping-postal-error-{{ $first->shopId }}" @enderror
                                                >
                                                @error("shipping_addresses.{$first->shopId}.postal_code")
                                                    <p id="shipping-postal-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>

                                            <div class="field !m-0 sm:col-span-2">
                                                <label for="shipping-city-{{ $first->shopId }}">Miasto</label>
                                                <input
                                                    id="shipping-city-{{ $first->shopId }}"
                                                    type="text"
                                                    name="shipping_addresses[{{ $first->shopId }}][city]"
                                                    value="{{ old("shipping_addresses.{$first->shopId}.city") }}"
                                                    maxlength="120"
                                                    autocomplete="address-level2"
                                                    data-shipping-required
                                                    @error("shipping_addresses.{$first->shopId}.city") aria-invalid="true" aria-describedby="shipping-city-error-{{ $first->shopId }}" @enderror
                                                >
                                                @error("shipping_addresses.{$first->shopId}.city")
                                                    <p id="shipping-city-error-{{ $first->shopId }}" role="alert">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        </div>
                                    </div>
                                @endif
                            </fieldset>
                        @endif

                        <fieldset class="space-y-3 @if ($showFulfilmentBlock) border-t border-line pt-4 @endif">
                            <legend class="mb-2 text-base font-semibold text-ink">
                                Sposób płatności: {{ $first->shopName }}
                            </legend>

                            @if ($meta['inStock'])
                                <div class="space-y-2">
                                    <label for="payment-online-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 py-2">
                                        <input
                                            id="payment-online-{{ $first->shopId }}"
                                            type="radio"
                                            name="payment_modes[{{ $first->shopId }}]"
                                            value="online"
                                            class="mt-1 shrink-0"
                                            data-payment-online
                                            @checked($selectedMode === 'online')
                                            required
                                        >
                                        <span>
                                            <strong class="block text-sm font-semibold text-ink">Płatność online (BLIK, szybki przelew, karta)</strong>
                                            <span class="block text-sm text-text-2">
                                                Oferta „Na stanie”: towar jest rezerwowany natychmiast. Masz {{ $checkoutPaymentMinutes }}{{ $nb }}min na opłacenie online. Bez dodatkowych opłat za wybór metody płatności.
                                            </span>
                                        </span>
                                    </label>
                                    <p class="mb-0 text-xs text-text-2">
                                        Oferty „Na stanie” są wiążące i wymagają płatności online. Płatność przy odbiorze w sklepie dotyczy ofert „Do potwierdzenia” z odbiorem osobistym.
                                    </p>
                                </div>
                            @elseif (! $meta['mixed'])
                                <div class="divide-y divide-line">
                                    @if ($meta['canOnline'] || ($meta['offersDelivery'] ?? false) || ($meta['offersShipping'] ?? false))
                                        <label for="payment-online-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 py-3" @if (! $meta['canOnline'] && (($meta['offersDelivery'] ?? false) || ($meta['offersShipping'] ?? false))) data-delivery-only-payment @endif>
                                            <input
                                                id="payment-online-{{ $first->shopId }}"
                                                type="radio"
                                                name="payment_modes[{{ $first->shopId }}]"
                                                value="online"
                                                class="mt-1 shrink-0"
                                                data-payment-online
                                                @checked($selectedMode === 'online')
                                                required
                                            >
                                            <span>
                                                <strong class="block text-sm font-semibold text-ink">Płatność online (BLIK, szybki przelew, karta)</strong>
                                                <span class="block text-sm text-text-2">
                                                    @if (! $meta['canOnline'] && (($meta['offersDelivery'] ?? false) || ($meta['offersShipping'] ?? false)))
                                                        Wymagana przy wyborze dowozu lokalnego lub wysyłki kurierskiej (po potwierdzeniu dostępności przez sklep).
                                                    @else
                                                        Zapłacisz online po potwierdzeniu dostępności towaru przez sklep.
                                                    @endif
                                                </span>
                                            </span>
                                        </label>
                                    @endif
                                    @if ($meta['canAtPickup'])
                                        <label for="payment-pickup-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 py-3" data-pickup-only-payment>
                                            <input
                                                id="payment-pickup-{{ $first->shopId }}"
                                                type="radio"
                                                name="payment_modes[{{ $first->shopId }}]"
                                                value="at_pickup"
                                                class="mt-1 shrink-0"
                                                data-payment-pickup
                                                @checked($selectedMode === 'at_pickup')
                                                required
                                            >
                                            <span>
                                                <strong class="block text-sm font-semibold text-ink">Płatność w sklepie przy odbiorze (gotówką lub kartą)</strong>
                                                <span class="block text-sm text-text-2">Płacisz bezpośrednio przy ladzie po potwierdzeniu dostępności przez sklep (wyłącznie przy odbiorze osobistym).</span>
                                            </span>
                                        </label>
                                    @endif
                                </div>
                            @endif
                        </fieldset>
                    </div>
                @endforeach

                @if (($anyOffersDelivery ?? false) || ($anyOffersShipping ?? false))
                    <p class="mt-6 border-t border-line pt-4 text-base font-semibold text-ink tabular-nums" role="status" aria-live="polite" data-checkout-total data-base-total="{{ $total }}">
                        Łącznie z wybraną dostawą: {{ $money($total) }}
                    </p>
                @endif

                <div class="field mt-6 border-t border-line pt-6">
                    <label for="phone">Telefon kontaktowy</label>
                    <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" required maxlength="32" autocomplete="tel" aria-describedby="phone-hint{{ $errors->has('phone') ? ' phone-error' : '' }}" @error('phone') aria-invalid="true" @enderror>
                    <small id="phone-hint">Sklep zadzwoni w sprawie odbioru zamówienia.</small>
                    @error('phone')<p id="phone-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <details class="my-6 border-t border-line pt-4" @if ($invoiceOpen) open @endif>
                    <summary class="min-h-11 cursor-pointer py-2 font-semibold text-ink">Dane do faktury na firmę (opcjonalnie)</summary>
                    <div class="space-y-4 pt-2 pb-2">
                        <label for="invoice_requested" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-3 text-sm font-semibold text-ink">
                            <input id="invoice_requested" type="checkbox" name="invoice_requested" value="1" class="shrink-0" @checked((bool) old('invoice_requested'))>
                            <span>Chcę fakturę na firmę (sklep nabije NIP na paragonie fiskalnym)</span>
                        </label>

                        <div class="field">
                            <label for="buyer_nip">NIP nabywcy</label>
                            <input id="buyer_nip" type="text" name="buyer_nip" value="{{ old('buyer_nip') }}" inputmode="numeric" maxlength="20" autocomplete="off" aria-describedby="buyer-nip-hint{{ $errors->has('buyer_nip') ? ' buyer-nip-error' : '' }}" @error('buyer_nip') aria-invalid="true" @enderror>
                            <small id="buyer-nip-hint">10 cyfr (możesz wpisać z myślnikami lub bez).</small>
                            @error('buyer_nip')<p id="buyer-nip-error" role="alert">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="company_name">Nazwa firmy</label>
                            <input id="company_name" type="text" name="company_name" value="{{ old('company_name') }}" maxlength="255" autocomplete="organization" @error('company_name') aria-invalid="true" aria-describedby="company-name-error" @enderror>
                            @error('company_name')<p id="company-name-error" role="alert">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="company_address">Adres siedziby firmy</label>
                            <input id="company_address" type="text" name="company_address" value="{{ old('company_address') }}" maxlength="255" autocomplete="street-address" @error('company_address') aria-invalid="true" aria-describedby="company-address-error" @enderror>
                            @error('company_address')<p id="company-address-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </details>

                @if ($needsLivingNotice)
                    <div class="my-6 border-t border-line pt-4" role="region" aria-labelledby="living-notice-heading">
                        <h3 id="living-notice-heading" class="!mt-0 !mb-2 text-base font-semibold text-ink">Pouczenie dotyczące żywych zwierząt</h3>
                        <p class="text-sm text-text-2">{{ $withdrawalNotice['text'] }}</p>
                        <label for="living_notice" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 pt-1 text-sm font-semibold text-ink">
                            <input id="living_notice" type="checkbox" name="living_notice" value="1" class="mt-1 shrink-0" @checked((bool) old('living_notice')) required @error('living_notice') aria-invalid="true" aria-describedby="living-notice-error" @enderror>
                            <span>Potwierdzam zapoznanie się z informacją o braku prawa odstąpienia od umowy dla żywych zwierząt.</span>
                        </label>
                        @error('living_notice')<p id="living-notice-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endif

                <div class="mt-6 flex flex-wrap items-center gap-4">
                    <x-button
                        type="submit"
                        :disabled="$blocked"
                        :aria-disabled="$blocked ? 'true' : null"
                        :aria-describedby="$blocked ? 'cart-submit-blocked' : null"
                    >
                        @if ($hasInStockGroups && ! $hasToConfirmGroups)
                            Kup i zapłać online
                        @elseif ($hasInStockGroups && $hasToConfirmGroups)
                            Złóż zamówienia i przejdź do płatności
                        @else
                            Wyślij do sklepów
                        @endif
                    </x-button>
                    @if ($blocked)
                        <p id="cart-submit-blocked" class="mb-0 text-sm text-danger" role="status">{{ $blockReason }}</p>
                    @endif
                </div>
            </form>
        </x-card>
    @endif
@endsection
