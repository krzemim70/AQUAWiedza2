<section @if ($nearbyOnly) id="oferty" @endif @class(['scroll-mt-24', 'card' => $productPage, 'border-t border-line pt-4' => ! $productPage && ! $offersOnly])>
    @if ($nearbyOnly)<h2>Oferty w okolicy</h2>@elseif ($productPage)<h2>Gdzie kupić</h2>@else<h3>Gdzie kupić</h3>@endif

    @if (! empty($lastPurchaseUnavailable))
        <p class="mt-3 text-sm text-muted">{{ $lastPurchaseUnavailable }}</p>
    @endif

    @forelse ($offers as $offer)
        @if ($loop->first)
            <ul class="offer-card-grid mt-4">
        @endif
        @php($offerThumb = $offerThumbnails[$offer->id] ?? null)
        @php($isLastPurchased = ($lastPurchasedOfferId ?? null) === $offer->id)
        <x-offer-card
            :offer="$offer"
            :name="$name"
            :thumbnail-url="$offerThumb !== null ? $offerThumb['url'] : ($thumbnailUrl ?? null)"
            :thumbnail-is-fallback="$offerThumb !== null ? $offerThumb['is_fallback'] : false"
            :can-cart="$canCart"
            :guest="$guest"
            :login-url="$loginUrl"
            :heading-tag="($nearbyOnly || $productPage) ? 'h3' : 'h4'"
            :show-seller-details="true"
            :last-purchased="$isLastPurchased"
            :last-purchase-note="$isLastPurchased ? ($lastPurchaseNote ?? null) : null"
        />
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

    @include('watches._card-action')
</section>
