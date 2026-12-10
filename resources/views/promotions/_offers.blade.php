<section aria-labelledby="promo-offers-heading">
    <h2 id="promo-offers-heading">{{ $heading }}</h2>

    @if ($cards === [] && ! empty($shippingFallback) && ! empty($shippingFallbackCards))
        <h3 class="mt-4 text-lg font-semibold">W Twojej okolicy brak ofert, oto oferty z wysyłką</h3>

        @if (! empty($showCityAlert))
            <div class="mt-4">
                <x-city-shop-alert :city="$cityAlertCity ?? null" :already-requested="$cityAlertRequested ?? false" />
            </div>
        @endif

        <ul class="offer-card-grid mt-6">
            @foreach ($shippingFallbackCards as $card)
                <x-offer-card
                    :offer="$card->offer"
                    :name="$card->recordName"
                    :thumbnail-url="$card->thumbnailUrl"
                    :can-cart="$canCart"
                    :guest="$guest"
                    :login-url="$loginUrl"
                />
            @endforeach
        </ul>
    @elseif ($cards === [])
        @if (! empty($showCityAlert))
            <div class="mt-4">
                <x-city-shop-alert :city="$cityAlertCity ?? null" :already-requested="$cityAlertRequested ?? false" />
            </div>
        @endif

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
                <x-button variant="secondary" :href="route('advisor')">Przejdź do Doradcy</x-button>
                @if ($filterState->hasActiveFilters())
                    <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                @endif
                @if ($selectedCity !== null)
                    <x-button variant="secondary" :href="$allPolandUrl">Pokaż promocje z całej Polski</x-button>
                @endif
            </div>
        </div>
    @else
        <ul class="offer-card-grid mt-6">
            @foreach ($cards as $card)
                <x-offer-card
                    :offer="$card->offer"
                    :name="$card->recordName"
                    :thumbnail-url="$card->thumbnailUrl"
                    :thumbnail-is-fallback="$card->thumbnailIsFallback"
                    :can-cart="$canCart"
                    :guest="$guest"
                    :login-url="$loginUrl"
                />
            @endforeach
        </ul>

        <x-listing-pagination :paginator="$paginator" />
    @endif
</section>
