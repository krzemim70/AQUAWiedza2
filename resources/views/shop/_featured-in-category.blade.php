@if (($featuredOffers ?? null) !== null && ! $featuredOffers->isEmpty())
    <x-featured-offers-block
        :groups="$featuredOffers"
        :title="$activeCategory !== null ? 'Promowane w dziale '.$activeCategory->name : 'Promowane w sklepie'"
        heading-id="shop-featured-title"
        :can-cart="$canCart"
        :guest="$guest"
        :login-url="$loginUrl"
        class="mb-8"
    />
@endif
