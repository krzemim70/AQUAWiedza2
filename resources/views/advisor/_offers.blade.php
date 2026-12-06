<section @if ($nearbyOnly) id="oferty" @endif @class(['scroll-mt-24', 'card' => $productPage, 'border-t border-line pt-4' => ! $productPage && ! $offersOnly])>
    @if ($nearbyOnly)<h2>Oferty w okolicy</h2>@elseif ($productPage)<h2>Gdzie kupić</h2>@else<h3>Gdzie kupić</h3>@endif

    @forelse ($offers as $offer)
        @if ($loop->first)
            <ul @class([
                'offer-card-grid m-0 mt-4 grid list-none gap-4 p-0 sm:grid-cols-2',
                'lg:grid-cols-3' => $productPage,
                'xl:grid-cols-3' => $offersOnly,
            ])>
        @endif
        @php
            $isPrimaryOffer = $productPage && $availableOffer !== null && $offer->id === $availableOffer->id;
        @endphp
        <x-offer-card
            :offer="$offer"
            :name="$name"
            :thumbnail-url="$thumbnailUrl ?? null"
            :can-cart="$canCart"
            :guest="$guest"
            :login-url="$loginUrl"
            :show-area="false"
            :heading-tag="($nearbyOnly || $productPage) ? 'h3' : 'h4'"
            :primary-action="$isPrimaryOffer"
            :show-seller-details="true"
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
