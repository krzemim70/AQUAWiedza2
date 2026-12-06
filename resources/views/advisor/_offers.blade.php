<section @if ($nearbyOnly) id="oferty" @endif @class(['scroll-mt-24', 'card' => $productPage, 'border-t border-line pt-4' => ! $productPage && ! $offersOnly])>
    @if ($nearbyOnly)<h2>Oferty w okolicy</h2>@elseif ($productPage)<h2>Gdzie kupić</h2>@else<h3>Gdzie kupić</h3>@endif

    @forelse ($offers as $offer)
        @if ($loop->first)<ul class="offer-list m-0 list-none divide-y divide-line p-0">@endif
        @php
            $offerValidTo = $offer->validTo->timezone(config('app.display_timezone'));
            $isPrimaryOffer = $productPage && $availableOffer !== null && $offer->id === $availableOffer->id;
        @endphp
        <li class="flex flex-wrap items-center justify-between gap-3 py-4">
            <div class="min-w-0 flex-1">
                <strong class="font-semibold">{{ $offer->shopName }}, {{ $offer->locationName }} ({{ $offer->locationCity }})</strong>
                @if ($offer->inStock)
                    <span class="ml-1 inline-flex items-center rounded-md border border-success-border bg-success-bg px-2 py-0.5 text-xs font-medium text-success">Na stanie</span>
                @endif
                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                    <x-offer-shipping-badges :offer="$offer" />
                </div>
                @if ($offer->locationAddress !== '')
                    <span class="text-muted">· {{ $offer->locationAddress }}</span>
                @endif
                @if ($offer->offersDelivery())
                    <span class="text-muted">· Dowóz do {{ $offer->deliveryRadiusKm }} km od {{ $offer->locationCity }}</span>
                @endif
                <x-shop-rating :average="$offer->shopRatingAvg" :count="$offer->shopRatingCount"
                    :shop-id="$offer->shopId" :shop-name="$offer->shopName" />
                @if ($offer->variant !== '')<div>Wariant: {{ $offer->variant }}</div>@endif
                <div>
                    <x-offer-price :offer="$offer" />
                    <span class="text-muted">
                        @if ($offer->freeQty > 0)
                            · {{ $productPage ? 'Dostępna' : 'dostępna' }} ilość: {{ $offer->freeQty }}
                        @else
                            · Chwilowo niedostępna
                        @endif
                    </span>
                </div>
                <small>Oferta ważna do <time datetime="{{ $offerValidTo->toIso8601String() }}">{{ $offerValidTo->format('d.m.Y') }}</time></small>
                <x-seller-omnibus-card :offer="$offer" />
            </div>
            @if ($canCart && $offer->freeQty > 0)
                <form method="POST" action="{{ route('cart.add') }}" data-cart-add-form class="flex flex-wrap items-end gap-2">
                    @csrf
                    <input type="hidden" name="offer_id" value="{{ $offer->id }}">
                    <label class="!m-0 w-20">
                        Ilość
                        <input type="number" name="qty" value="1" min="1" max="{{ $offer->freeQty }}" required>
                    </label>
                    <x-button type="submit" :variant="$isPrimaryOffer ? 'primary' : 'secondary'" :aria-label="'Dodaj do koszyka: '.$name.', '.$offer->shopName">Dodaj do koszyka</x-button>
                </form>
            @endif
        </li>
        @if ($loop->last)</ul>@endif
    @empty
        <p class="!mb-0 text-muted">
            @if ($nearbyOnly && ! $hasCity)
                Brak miasta w danych konta.
            @elseif ($nearbyOnly)
                Brak ofert w sklepach w Twoim mieście.
            @else
                {{ $productPage ? 'Brak ofert w sklepach.' : 'Brak ofert w sklepach w okolicy' }}
            @endif
        </p>
    @endforelse

    @if ($guest && $availableOffer)
        <x-button :href="$loginUrl" variant="secondary" :aria-label="'Zaloguj się, aby kupić: '.$name">Zaloguj się, aby kupić</x-button>
    @endif
    @include('watches._card-action')
</section>
