@props([
    'offer',
    'name',
    'thumbnailUrl' => null,
    'href' => null,
    'shopUrl' => null,
    'canCart' => false,
    'guest' => false,
    'loginUrl' => null,
    'showArea' => true,
    'headingTag' => 'h3',
    'compact' => false,
    'interceptCart' => true,
    'primaryAction' => false,
    'showSellerDetails' => false,
])

@php
    $available = $offer->freeQty > 0;
    $isPromo = $offer->promoEndsAt !== null && $offer->lowestPriorGrosze !== null;
    $resolvedHref = $href ?? route('catalog.show', [$offer->area->value, $offer->legacyId]);
    $resolvedShopUrl = $shopUrl ?? route('shops.reviews.index', $offer->shopId);
    $resolvedLoginUrl = $loginUrl ?? route('login', ['wroc' => request()->getRequestUri()]);
    $city = trim($offer->locationCity) !== '' ? $offer->locationCity : 'brak danych';
    $tag = in_array($headingTag, ['h2', 'h3', 'h4'], true) ? $headingTag : 'h3';
    $linkAriaLabel = $name
        .($offer->variant !== '' ? ' ('.$offer->variant.')' : '')
        .', '.$offer->shopName
        .(! $available ? ', niedostępna' : '');
@endphp

<li
    {{ $attributes->class([
        'card offer-card',
        'offer-card-unavailable' => ! $available,
        'offer-card-compact' => $compact,
    ]) }}
    data-offer-card
    data-offer-id="{{ $offer->id }}"
    @if (! $available) data-offer-unavailable @endif
>
    <div class="offer-card-body">
        <div class="offer-card-media">
            @if ($thumbnailUrl !== null && $thumbnailUrl !== '')
                <img
                    src="{{ $thumbnailUrl }}"
                    alt="{{ $name }}"
                    width="400"
                    height="300"
                    loading="lazy"
                    decoding="async"
                    class="offer-card-img"
                >
            @else
                <div class="offer-card-placeholder" aria-hidden="true">
                    <span>Zdjęcie w przygotowaniu</span>
                </div>
            @endif
        </div>

        <div class="offer-card-badges">
            @if ($showArea)
                <span class="offer-card-badge offer-card-badge-area">{{ $offer->area->label() }}</span>
            @endif
            @if ($available && $offer->inStock)
                <span class="offer-card-badge offer-card-badge-instock">Na stanie</span>
            @endif
            @if ($isPromo)
                <span class="offer-card-badge offer-card-badge-promo">Promocja</span>
            @endif
            @if (! $available)
                <span class="offer-card-badge offer-card-badge-unavailable">Niedostępna</span>
            @endif
        </div>

        <{{ $tag }} class="offer-card-title">
            <a href="{{ $resolvedHref }}" class="offer-card-link" aria-label="{{ $linkAriaLabel }}">
                {{ $name }}
            </a>
        </{{ $tag }}>

        @if ($offer->variant !== '')
            <p class="offer-card-variant">Wariant: {{ $offer->variant }}</p>
        @endif

        <p class="offer-card-seller">
            <a
                href="{{ $resolvedShopUrl }}"
                class="offer-card-shop-link"
                aria-label="{{ $offer->shopName }}, opinie i profil sklepu"
            >{{ $offer->shopName }}</a><span aria-hidden="true">,</span>
            <span>@if (trim($offer->locationName) !== ''){{ $offer->locationName }} ({{ $city }})@else{{ $city }}@endif</span>
            @if ($offer->offersDelivery())
                <span aria-hidden="true">·</span>
                <span>Dowóz do {{ $offer->deliveryRadiusKm }} km od {{ $city }}</span>
            @endif
        </p>

        @if (! $compact && ($offer->shopRatingAvg !== null || $showSellerDetails))
            <div class="offer-card-above">
                <x-shop-rating
                    :average="$offer->shopRatingAvg"
                    :count="$offer->shopRatingCount"
                    :shop-id="$offer->shopId"
                    :shop-name="$offer->shopName"
                />
            </div>
        @endif

        <div class="offer-card-price">
            <x-offer-price :offer="$offer" />
        </div>

        @if ($showSellerDetails)
            <div class="offer-card-above">
                <x-seller-omnibus-card :offer="$offer" />
            </div>
        @endif
    </div>

    @if ($available && ($canCart || $guest))
        <div class="offer-card-actions offer-card-above">
            @if ($canCart)
                <form
                    method="POST"
                    action="{{ route('cart.add') }}"
                    @if ($interceptCart) data-cart-add-form @endif
                    class="w-full"
                >
                    @csrf
                    <input type="hidden" name="offer_id" value="{{ $offer->id }}">
                    <input type="hidden" name="qty" value="1">
                    <x-button
                        type="submit"
                        :variant="$primaryAction ? 'primary' : 'secondary'"
                        class="w-full"
                        :aria-label="'Dodaj do koszyka: '.$name.', '.$offer->shopName"
                    >
                        <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                        Dodaj do koszyka
                    </x-button>
                </form>
            @elseif ($guest)
                <x-button
                    variant="secondary"
                    :href="$resolvedLoginUrl"
                    class="w-full"
                    :aria-label="'Zaloguj się, aby kupić: '.$name.', '.$offer->shopName"
                >
                    Zaloguj się, aby kupić
                </x-button>
            @endif
        </div>
    @endif
</li>
