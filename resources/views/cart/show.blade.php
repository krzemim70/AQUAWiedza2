@extends('layouts.public')

@section('title', 'Koszyk — Aikwarium')

@section('content')
    <h1>Koszyk</h1>

    @if (session('status'))
        <x-alert role="status" aria-live="polite">{{ session('status') }}</x-alert>
    @endif
    @if (is_array(session('reorder_notices')) && session('reorder_notices') !== [])
        <x-alert type="info" role="status" aria-live="polite">
            <ul class="m-0 list-disc pl-5">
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
        <x-empty-state>Twój koszyk jest pusty. Ofert szukaj w <a href="{{ route('advisor.tank') }}">Doradcy</a>, w sekcji „Gdzie kupić”.</x-empty-state>
    @else
        @foreach ($groups as $lines)
            @php($first = $lines->first())
            @php($meta = $shopMeta[$first->shopId] ?? ['mode' => 'to_confirm', 'inStock' => false, 'mixed' => false, 'canOnline' => false, 'canAtPickup' => true, 'defaultPaymentMode' => 'at_pickup'])
            @php($seller = $sellers[$first->shopId] ?? null)
            <x-card class="cart-shop mb-6">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="!mb-0">{{ $first->shopName }}</h2>
                    @if ($meta['inStock'])
                        <span class="inline-flex items-center rounded-full border border-aqua bg-aqua-50 px-3 py-1 text-xs font-semibold text-ink">
                            Na stanie — odbiór {{ $first->locationName }}
                        </span>
                    @elseif ($meta['mixed'])
                        <span class="inline-flex items-center rounded-full border border-line bg-tint px-3 py-1 text-xs font-semibold text-ink">
                            Mieszane tryby realizacji
                        </span>
                    @else
                        <span class="inline-flex items-center rounded-full border border-line bg-tint px-3 py-1 text-xs font-semibold text-ink">
                            Dostępność do potwierdzenia
                        </span>
                    @endif
                </div>
                @php($rating = $lines->first(fn ($line) => $line->shopRating !== null)?->shopRating)
                @if ($rating !== null)
                    <x-shop-rating :average="$rating->average" :count="$rating->count"
                        :shop-id="$first->shopId" :shop-name="$first->shopName" />
                @endif
                @if ($meta['offersDelivery'] ?? false)
                    <p>
                        Odbiór osobisty: <strong>{{ $first->locationName }}</strong>, {{ $first->locationAddress }}
                        · <strong>Dowóz do {{ $meta['deliveryRadiusKm'] }} km od {{ $meta['locationCity'] }}</strong>
                        @if ($meta['deliveryFeeGrosze'] === 0)
                            (darmowy dowóz)
                        @elseif ($meta['effectiveDeliveryFeeGrosze'] === 0 && $meta['deliveryFreeFromGrosze'] !== null)
                            (darmowy dowóz od {{ number_format($meta['deliveryFreeFromGrosze'] / 100, 2, ',', ' ') }} zł)
                        @else
                            (opłata: {{ number_format($meta['deliveryFeeGrosze'] / 100, 2, ',', ' ') }} zł@if ($meta['deliveryFreeFromGrosze'] !== null), darmowy od {{ number_format($meta['deliveryFreeFromGrosze'] / 100, 2, ',', ' ') }} zł@endif)
                        @endif
                    </p>
                @else
                    <p>Odbiór osobisty w sklepie (brak dowozu): <strong>{{ $first->locationName }}</strong>, {{ $first->locationAddress }}</p>
                @endif
                @if ($meta['mixed'])
                    <x-alert type="error" role="alert">
                        W tym sklepie masz jednocześnie oferty „Na stanie” oraz „Do potwierdzenia”. Złóż je jako osobne zamówienia (usuń chwilowo pozycje jednego rodzaju).
                    </x-alert>
                @endif
                <x-seller-omnibus-card :seller="$seller" :name="$first->shopName" :open="true" class="mb-4" />
                <div class="table-scroll">
                    <table>
                        <thead>
                            <tr><th>Pozycja</th><th>Cena</th><th>Ilość</th><th>Razem</th><th></th></tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $line)
                                <tr>
                                    <td>
                                        {{ $line->name }}@if ($line->variant !== '') ({{ $line->variant }})@endif
                                        <br>
                                        <small>{{ $line->inStock ? 'Na stanie — Kup i zapłać' : 'Dostępność do potwierdzenia' }}</small>
                                        @if ($line->issue)
                                            <br><small role="alert">{{ $line->issue }}</small>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($line->offer)<x-offer-price :offer="$line->offer" :strong="false" />@else{{ number_format($line->priceGrosze / 100, 2, ',', ' ') }} zł @endif
                                    </td>
                                    <td>
                                        <form method="POST" action="{{ route('cart.update', $line->offerId) }}">
                                            @csrf @method('PATCH')
                                            <input type="number" name="qty" value="{{ $line->qty }}" min="0" aria-label="Ilość: {{ $line->name }}">
                                            <small>dostępna ilość: {{ $line->freeQty }}</small>
                                            <x-button variant="secondary">Zmień</x-button>
                                        </form>
                                    </td>
                                    <td>{{ number_format($line->total() / 100, 2, ',', ' ') }} zł</td>
                                    <td>
                                        <form method="POST" action="{{ route('cart.remove', $line->offerId) }}">
                                            @csrf @method('DELETE')
                                            <x-button variant="secondary">Usuń</x-button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="mt-4 mb-0"><strong>Suma w sklepie: {{ number_format($lines->sum(fn ($l) => $l->total()) / 100, 2, ',', ' ') }} zł</strong></p>
            </x-card>
        @endforeach

        <p><strong>Razem: {{ number_format($total / 100, 2, ',', ' ') }} zł</strong></p>

        @if ($priceChanged)
            <form method="POST" action="{{ route('cart.prices') }}" class="mb-6">
                @csrf
                <x-button variant="secondary">Zaakceptuj aktualne ceny</x-button>
            </form>
        @endif

        @php($invoiceOpen = (bool) old('invoice_requested') || $errors->hasAny(['buyer_nip', 'company_name', 'company_address']))

        <x-card>
            <h2>{{ $hasInStockGroups && ! $hasToConfirmGroups ? 'Kup i zapłać online' : 'Wyślij do sklepów' }}</h2>
            @if ($hasInStockGroups && ! $hasToConfirmGroups)
                <p>Zamówienie „Na stanie” z odbiorem osobistym: towar jest rezerwowany w magazynie sklepu natychmiast po złożeniu zamówienia, a następnie przechodzisz do płatności online (czas na opłacenie: {{ $checkoutPaymentMinutes }} min).</p>
            @elseif ($hasInStockGroups && $hasToConfirmGroups)
                <p>Koszyk zawiera zarówno oferty „Na stanie” (natychmiastowa rezerwacja i płatność online), jak i oferty „Do potwierdzenia” (decyzja sklepu przed realizacją). Dla każdego sklepu powstanie osobne zamówienie.</p>
            @else
                <p>Rezerwacja online z odbiorem osobistym — płacisz gotówką lub kartą bezpośrednio w sklepie przy odbiorze towaru (po potwierdzeniu dostępności przez sklep).</p>
                <p>Powstanie {{ $groups->count() }} {{ $groups->count() === 1 ? 'zamówienie' : 'zamówień' }} (po jednym w każdym sklepie). Każdy sklep zdecyduje o swoim zamówieniu i zarezerwuje dostępne sztuki.</p>
            @endif
            <p>Każdy sklep zobaczy Twój nick ({{ auth()->user()->name }}), adres e-mail ({{ auth()->user()->email }}) i telefon podany poniżej. Adres dostawy przekazujemy wyłącznie przy wyborze dowozu lokalnego (a dane firmy wyłącznie, gdy poprosisz o fakturę).</p>

            <form method="POST" action="{{ route('cart.submit') }}">
                @csrf
                <input type="hidden" name="key" value="{{ $key }}">

                @foreach ($groups as $lines)
                    @php($first = $lines->first())
                    @php($meta = $shopMeta[$first->shopId])
                    @php($selectedFulfilment = (string) old("fulfilment_methods.{$first->shopId}", 'pickup'))
                    @php($selectedMode = (string) old("payment_modes.{$first->shopId}", $selectedFulfilment === 'delivery' ? 'online' : $meta['defaultPaymentMode']))
                    @php($selectedLocalityId = (string) old("delivery_addresses.{$first->shopId}.locality_id", ''))
                    <div
                        class="my-4 space-y-4"
                        data-cart-shop="{{ $first->shopId }}"
                        data-offers-delivery="{{ ($meta['offersDelivery'] ?? false) ? '1' : '0' }}"
                        data-location-id="{{ $meta['locationId'] ?? $first->locationId }}"
                        data-location-lat="{{ $meta['locationLatitude'] ?? '' }}"
                        data-location-lon="{{ $meta['locationLongitude'] ?? '' }}"
                        data-delivery-radius="{{ $meta['deliveryRadiusKm'] ?? '' }}"
                        data-delivery-fee="{{ $meta['effectiveDeliveryFeeGrosze'] ?? 0 }}"
                        data-localities-url="{{ route('cart.localities') }}"
                    >
                        @if (($meta['offersDelivery'] ?? false) && ! $meta['mixed'])
                            <fieldset class="rounded-xl border border-line bg-tint/40 p-4">
                                <legend class="px-1 text-sm font-bold text-ink">
                                    Sposób realizacji — {{ $first->shopName }}
                                </legend>
                                <div class="space-y-2 pt-2">
                                    <label for="fulfilment-pickup-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3">
                                        <input
                                            id="fulfilment-pickup-{{ $first->shopId }}"
                                            type="radio"
                                            name="fulfilment_methods[{{ $first->shopId }}]"
                                            value="pickup"
                                            class="mt-1 shrink-0"
                                            data-fulfilment-radio
                                            @checked($selectedFulfilment !== 'delivery')
                                            required
                                        >
                                        <span>
                                            <strong class="block text-sm text-ink">Odbiór osobisty (0,00 zł)</strong>
                                            <span class="block text-sm text-text-2">
                                                {{ $first->locationName }}, {{ $first->locationAddress }}
                                            </span>
                                        </span>
                                    </label>

                                    <label for="fulfilment-delivery-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3">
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
                                            <strong class="block text-sm text-ink">
                                                Dowóz lokalny do {{ $meta['deliveryRadiusKm'] }} km od {{ $meta['locationCity'] }}
                                                —
                                                @if ($meta['effectiveDeliveryFeeGrosze'] === 0)
                                                    darmowy
                                                @else
                                                    {{ number_format($meta['effectiveDeliveryFeeGrosze'] / 100, 2, ',', ' ') }} zł
                                                @endif
                                            </strong>
                                            <span class="block text-sm text-text-2">
                                                @if ($meta['deliveryFeeGrosze'] === 0)
                                                    Bez opłaty za dowóz.
                                                @elseif ($meta['effectiveDeliveryFeeGrosze'] === 0 && $meta['deliveryFreeFromGrosze'] !== null)
                                                    Twoje zamówienie przekracza próg darmowego dowozu ({{ number_format($meta['deliveryFreeFromGrosze'] / 100, 2, ',', ' ') }} zł).
                                                @else
                                                    Opłata za dowóz: {{ number_format($meta['deliveryFeeGrosze'] / 100, 2, ',', ' ') }} zł.@if ($meta['deliveryFreeFromGrosze'] !== null) Darmowy dowóz od {{ number_format($meta['deliveryFreeFromGrosze'] / 100, 2, ',', ' ') }} zł.@endif
                                                @endif
                                                Dowóz lokalny wymaga płatności online (bez płatności przy odbiorze).
                                            </span>
                                        </span>
                                    </label>
                                </div>

                                @error("fulfilment_methods.{$first->shopId}")
                                    <p role="alert" class="mt-2">{{ $message }}</p>
                                @enderror

                                <div class="mt-4 space-y-3 rounded-lg border border-line bg-white p-4" data-delivery-fields>
                                    <p class="!mt-0 !mb-1 text-sm font-semibold text-ink">Adres dostawy — {{ $first->shopName }}</p>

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
                                            <option value="">— Wybierz miejscowość z listy —</option>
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

                                    <div class="grid gap-3 sm:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                                        <div class="field !m-0">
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
                            </fieldset>
                        @endif

                        <fieldset class="rounded-xl border border-line bg-tint/40 p-4">
                            <legend class="px-1 text-sm font-bold text-ink">
                                Sposób płatności — {{ $first->shopName }}
                            </legend>

                            @if ($meta['inStock'])
                                <div class="space-y-2 pt-2">
                                    <label for="payment-online-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3">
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
                                            <strong class="block text-sm text-ink">Płatność online (BLIK, szybki przelew, karta)</strong>
                                            <span class="block text-sm text-text-2">
                                                Oferta „Na stanie” — towar jest rezerwowany natychmiast. Masz {{ $checkoutPaymentMinutes }} min na opłacenie online. Bez dodatkowych opłat za wybór metody płatności.
                                            </span>
                                        </span>
                                    </label>
                                    <p class="mb-0 text-xs text-text-2">
                                        Oferty „Na stanie” są wiążące i wymagają płatności online. Płatność przy odbiorze w sklepie dotyczy ofert „Do potwierdzenia” z odbiorem osobistym.
                                    </p>
                                </div>
                            @elseif (! $meta['mixed'])
                                <div class="space-y-2 pt-2">
                                    @if ($meta['canOnline'] || ($meta['offersDelivery'] ?? false))
                                        <label for="payment-online-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3" @if (! $meta['canOnline'] && ($meta['offersDelivery'] ?? false)) data-delivery-only-payment @endif>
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
                                                <strong class="block text-sm text-ink">Płatność online (BLIK, szybki przelew, karta)</strong>
                                                <span class="block text-sm text-text-2">
                                                    @if (! $meta['canOnline'] && ($meta['offersDelivery'] ?? false))
                                                        Wymagana przy wyborze dowozu lokalnego (po potwierdzeniu dostępności przez sklep).
                                                    @else
                                                        Zapłacisz online po potwierdzeniu dostępności towaru przez sklep.
                                                    @endif
                                                </span>
                                            </span>
                                        </label>
                                    @endif
                                    @if ($meta['canAtPickup'])
                                        <label for="payment-pickup-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3" data-pickup-only-payment>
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
                                                <strong class="block text-sm text-ink">Płatność w sklepie przy odbiorze (gotówką lub kartą)</strong>
                                                <span class="block text-sm text-text-2">Płacisz bezpośrednio przy ladzie po potwierdzeniu dostępności przez sklep (wyłącznie przy odbiorze osobistym).</span>
                                            </span>
                                        </label>
                                    @endif
                                </div>
                            @endif
                        </fieldset>
                    </div>
                @endforeach

                @if ($anyOffersDelivery ?? false)
                    <p class="my-4 text-base font-semibold text-ink" role="status" aria-live="polite" data-checkout-total data-base-total="{{ $total }}">
                        Łącznie z wybranym dowozem: {{ number_format($total / 100, 2, ',', ' ') }} zł
                    </p>
                @endif

                <div class="field">
                    <label for="phone">Telefon kontaktowy</label>
                    <input id="phone" type="tel" name="phone" value="{{ old('phone') }}" required maxlength="32" autocomplete="tel" @error('phone') aria-invalid="true" aria-describedby="phone-error" @enderror>
                    @error('phone')<p id="phone-error" role="alert">{{ $message }}</p>@enderror
                </div>

                <details class="my-4 rounded-xl border border-line bg-tint/60 px-4 py-2" @if ($invoiceOpen) open @endif>
                    <summary class="min-h-11 cursor-pointer py-2 font-semibold text-ink">Dane do faktury na firmę (opcjonalnie)</summary>
                    <div class="space-y-4 pt-2 pb-2">
                        <label for="invoice_requested" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2.5 text-sm font-semibold text-ink">
                            <input id="invoice_requested" type="checkbox" name="invoice_requested" value="1" @checked((bool) old('invoice_requested'))>
                            <span>Chcę fakturę na firmę (sklep nabije NIP na paragonie fiskalnym)</span>
                        </label>

                        <div class="field">
                            <label for="buyer_nip">NIP nabywcy</label>
                            <input id="buyer_nip" type="text" name="buyer_nip" value="{{ old('buyer_nip') }}" inputmode="numeric" maxlength="20" autocomplete="off" @error('buyer_nip') aria-invalid="true" aria-describedby="buyer-nip-error" @enderror>
                            <small>10 cyfr (możesz wpisać z myślnikami lub bez).</small>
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
                    <div class="my-4 rounded-xl border border-aqua bg-aqua-50 p-4" role="region" aria-labelledby="living-notice-heading">
                        <h3 id="living-notice-heading" class="!mt-0 !mb-2 text-base font-bold text-ink">Pouczenie dotyczące żywych zwierząt</h3>
                        <p class="text-sm text-text-2">{{ $withdrawalNotice['text'] }}</p>
                        <label for="living_notice" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-2.5 pt-1 text-sm font-semibold text-ink">
                            <input id="living_notice" type="checkbox" name="living_notice" value="1" class="mt-1 shrink-0" @checked((bool) old('living_notice')) required @error('living_notice') aria-invalid="true" aria-describedby="living-notice-error" @enderror>
                            <span>Potwierdzam zapoznanie się z informacją o braku prawa odstąpienia od umowy dla żywych zwierząt.</span>
                        </label>
                        @error('living_notice')<p id="living-notice-error" role="alert">{{ $message }}</p>@enderror
                    </div>
                @endif

                <x-button :disabled="$blocked">
                    @if ($hasInStockGroups && ! $hasToConfirmGroups)
                        Kup i zapłać online
                    @elseif ($hasInStockGroups && $hasToConfirmGroups)
                        Złóż zamówienia i przejdź do płatności
                    @else
                        Wyślij do sklepów
                    @endif
                </x-button>
            </form>
        </x-card>
    @endif
@endsection
