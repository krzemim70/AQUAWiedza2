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
                <p>Odbiór osobisty w sklepie (brak dowozu): <strong>{{ $first->locationName }}</strong>, {{ $first->locationAddress }}</p>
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
            <p>Każdy sklep zobaczy Twój nick ({{ auth()->user()->name }}), adres e-mail ({{ auth()->user()->email }}) i telefon podany poniżej. Nie przekazujemy imienia, nazwiska ani adresu (chyba że podasz dane firmy do faktury).</p>

            <form method="POST" action="{{ route('cart.submit') }}">
                @csrf
                <input type="hidden" name="key" value="{{ $key }}">

                @foreach ($groups as $lines)
                    @php($first = $lines->first())
                    @php($meta = $shopMeta[$first->shopId])
                    @php($selectedMode = (string) old("payment_modes.{$first->shopId}", $meta['defaultPaymentMode']))
                    <fieldset class="my-4 rounded-xl border border-line bg-tint/40 p-4">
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
                                        @checked($selectedMode === 'online')
                                        required
                                    >
                                    <span>
                                        <strong class="block text-sm text-ink">Płatność online (BLIK, szybki przelew, karta)</strong>
                                        <span class="block text-sm text-text-2">
                                            Oferta „Na stanie” — towar jest rezerwowany natychmiast. Masz {{ $checkoutPaymentMinutes }} min na opłacenie online. Odbiór osobisty w sklepie po podaniu 6-cyfrowego kodu odbioru. Bez dodatkowych opłat za wybór metody płatności.
                                        </span>
                                    </span>
                                </label>
                                <p class="mb-0 text-xs text-text-2">
                                    Oferty „Na stanie” są wiążące i wymagają płatności online. Płatność przy odbiorze w sklepie dotyczy ofert „Do potwierdzenia”.
                                </p>
                            </div>
                        @elseif (! $meta['mixed'])
                            <div class="space-y-2 pt-2">
                                @if ($meta['canOnline'])
                                    <label for="payment-online-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3">
                                        <input
                                            id="payment-online-{{ $first->shopId }}"
                                            type="radio"
                                            name="payment_modes[{{ $first->shopId }}]"
                                            value="online"
                                            class="mt-1 shrink-0"
                                            @checked($selectedMode === 'online')
                                            required
                                        >
                                        <span>
                                            <strong class="block text-sm text-ink">Płatność online (BLIK, szybki przelew, karta)</strong>
                                            <span class="block text-sm text-text-2">Zapłacisz online po potwierdzeniu dostępności towaru przez sklep. Odbiór osobisty w sklepie.</span>
                                        </span>
                                    </label>
                                @endif
                                @if ($meta['canAtPickup'])
                                    <label for="payment-pickup-{{ $first->shopId }}" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3">
                                        <input
                                            id="payment-pickup-{{ $first->shopId }}"
                                            type="radio"
                                            name="payment_modes[{{ $first->shopId }}]"
                                            value="at_pickup"
                                            class="mt-1 shrink-0"
                                            @checked($selectedMode === 'at_pickup')
                                            required
                                        >
                                        <span>
                                            <strong class="block text-sm text-ink">Płatność w sklepie przy odbiorze (gotówką lub kartą)</strong>
                                            <span class="block text-sm text-text-2">Płacisz bezpośrednio przy ladzie po potwierdzeniu dostępności przez sklep.</span>
                                        </span>
                                    </label>
                                @endif
                            </div>
                        @endif
                    </fieldset>
                @endforeach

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
