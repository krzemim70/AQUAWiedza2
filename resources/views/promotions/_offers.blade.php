<section aria-labelledby="promo-offers-heading">
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="promo-offers-heading">{{ $heading }}</h2>
        <p class="!mb-0 text-sm text-muted tabular-nums">
            @if ($selectedCity !== null)
                Miasto: {{ $selectedCity }} ·
            @else
                Cała Polska ·
            @endif
            Liczba ofert: {{ $paginator->total() }}
        </p>
    </div>

    @if ($cards === [])
        <div class="empty-state mt-6">
            <x-heroicon-o-tag aria-hidden="true" />
            <h3 class="!mb-2">
                @if ($filterState->hasActiveFilters())
                    @if ($selectedCity !== null && $filterState->activeFilterCount() === 1)
                        Brak aktywnych promocji w wybranym mieście.
                    @elseif ($selectedArea !== null && $filterState->activeFilterCount() === 1)
                        Brak aktywnych promocji w wybranym obszarze.
                    @else
                        Brak aktywnych promocji dla wybranych filtrów.
                    @endif
                @else
                    Brak aktywnych promocji.
                @endif
            </h3>
            <p class="!mb-4 text-text-2">
                Pokazujemy wyłącznie dostępne oferty sklepów z pełną historią ceny przed obniżką.
            </p>
            <div class="flex flex-wrap gap-3">
                @if ($filterState->hasActiveFilters())
                    <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                @endif
                @if ($selectedCity !== null)
                    <x-button variant="secondary" :href="$allPolandUrl">Pokaż promocje z całej Polski</x-button>
                @endif
            </div>
        </div>
    @else
        <ul class="mt-6 grid list-none gap-6 p-0 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($cards as $card)
                @php($catalogUrl = route('catalog.show', [$card->area->value, $card->offer->legacyId]))
                <li class="card flex min-w-0 flex-col justify-between gap-4">
                    <div class="space-y-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="inline-flex items-center rounded-md border border-line bg-tint px-2 py-1 text-sm font-medium text-text-2">
                                {{ $card->area->label() }}
                            </span>
                            @if ($card->offer->inStock)
                                <span class="inline-flex items-center rounded-md border border-success-border bg-success-bg px-2 py-1 text-xs font-medium text-success">
                                    Na stanie
                                </span>
                            @endif
                            <x-offer-shipping-badges :offer="$card->offer" />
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
                            · {{ $card->offer->locationName }} ({{ $card->offer->locationCity }})@if ($card->offer->locationAddress !== ''), {{ $card->offer->locationAddress }}@endif
                            @if ($card->offer->offersDelivery())
                                · Dowóz do {{ $card->offer->deliveryRadiusKm }} km od {{ $card->offer->locationCity }}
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
                            Dostępna ilość: {{ $card->offer->freeQty }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 border-t border-line pt-4">
                        @if ($canCart)
                            <form method="POST" action="{{ route('cart.add') }}" data-cart-add-form>
                                @csrf
                                <input type="hidden" name="offer_id" value="{{ $card->offer->id }}">
                                <input type="hidden" name="qty" value="1">
                                <x-button type="submit" variant="secondary" :aria-label="'Do koszyka: '.$card->recordName.', '.$card->offer->shopName">
                                    <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                                    Do koszyka
                                </x-button>
                            </form>
                            <x-button variant="secondary" :href="$catalogUrl">Zobacz kartę produktu</x-button>
                        @else
                            <x-button variant="secondary" :href="$catalogUrl">Zobacz kartę produktu</x-button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        <x-listing-pagination :paginator="$paginator" />
    @endif
</section>
