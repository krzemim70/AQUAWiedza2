@php
    $catalogUrl = route('catalog.show', [$card->offer->area->value, $card->offer->legacyId]);
@endphp
<li class="card flex min-w-0 flex-col justify-between gap-4">
    <div class="space-y-2">
        <a href="{{ $catalogUrl }}" class="block overflow-hidden rounded-md border border-line bg-tint">
            @if ($card->thumbnailUrl !== null)
                <img
                    src="{{ $card->thumbnailUrl }}"
                    alt="{{ $card->recordName }}"
                    width="400"
                    height="300"
                    loading="lazy"
                    decoding="async"
                    class="aspect-[4/3] w-full object-contain"
                >
            @else
                <div class="flex aspect-[4/3] w-full items-center justify-center p-4 text-center text-xs text-muted">
                    <span>Zdjęcie w przygotowaniu</span>
                </div>
            @endif
        </a>

        <div class="flex flex-wrap items-center gap-2 pt-1">
            <span class="inline-flex items-center rounded-md border border-line bg-tint px-2 py-1 text-xs font-medium text-text-2">
                {{ $card->offer->area->label() }}
            </span>
            @if ($card->offer->inStock)
                <span class="inline-flex items-center rounded-md border border-success-border bg-success-bg px-2 py-1 text-xs font-medium text-success">
                    Na stanie
                </span>
            @endif
        </div>

        <h3 class="!mb-0 text-base font-semibold">
            <a href="{{ $catalogUrl }}" class="inline-flex min-h-11 items-center text-ink hover:text-aqua">
                {{ $card->recordName }}
            </a>
        </h3>

        @if ($card->offer->variant !== '')
            <p class="!mb-0 text-sm text-text-2">Wariant: {{ $card->offer->variant }}</p>
        @endif

        <p class="!mb-0 text-sm text-muted">
            <strong class="font-semibold text-ink">{{ $card->offer->shopName }}</strong>
            · {{ $card->offer->locationCity !== '' ? $card->offer->locationCity : 'brak danych' }}
            @if ($card->offer->offersDelivery())
                · Dowóz do {{ $card->offer->deliveryRadiusKm }}&nbsp;km
            @endif
        </p>

        @if ($card->offer->shopRatingAvg !== null)
            <x-shop-rating
                :average="$card->offer->shopRatingAvg"
                :count="$card->offer->shopRatingCount"
                :shop-id="$card->offer->shopId"
                :shop-name="$card->offer->shopName"
            />
        @endif

        <div class="pt-1 text-lg">
            <x-offer-price :offer="$card->offer" />
        </div>

        <p class="!mb-0 text-sm text-muted tabular-nums">
            @if ($card->offer->freeQty > 0)
                Dostępna ilość: {{ $card->offer->freeQty }}
            @else
                Chwilowo niedostępna
            @endif
        </p>
    </div>

    <div class="flex flex-wrap items-center gap-2 border-t border-line pt-4">
        @if ($canCart && $card->offer->freeQty > 0)
            <form method="POST" action="{{ route('cart.add') }}">
                @csrf
                <input type="hidden" name="offer_id" value="{{ $card->offer->id }}">
                <input type="hidden" name="qty" value="1">
                <x-button type="submit" variant="secondary" :aria-label="'Do koszyka: '.$card->recordName.', '.$card->offer->shopName">
                    <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                    Do koszyka
                </x-button>
            </form>
        @elseif ($guest && $card->offer->freeQty > 0)
            <x-button variant="secondary" :href="$loginUrl" :aria-label="'Zaloguj się, aby kupić: '.$card->recordName">
                Zaloguj się, aby kupić
            </x-button>
        @endif
        <x-button variant="secondary" :href="$catalogUrl">Zobacz produkt</x-button>
    </div>
</li>
