@props([
    'offer',
    'name',
    'thumbnailUrl' => null,
    'href' => null,
    'shopUrl' => null,
    'canCart' => false,
    'guest' => false,
    'loginUrl' => null,
    'headingTag' => 'h3',
    'compact' => false,
    'interceptCart' => true,
    'showSellerDetails' => false,
    'featured' => false,
    'reason' => null,
    'evidence' => [],
])

@php
    $available = $offer->freeQty > 0;
    $isPromo = $offer->promoEndsAt !== null && $offer->lowestPriorGrosze !== null;
    $resolvedHref = $href ?? route('catalog.show', [$offer->area->value, $offer->legacyId]);
    $resolvedShopUrl = $shopUrl ?? route('shops.reviews.index', $offer->shopId);
    $resolvedLoginUrl = $loginUrl ?? str_replace('%2F', '/', route('login', ['wroc' => request()->getRequestUri()]));
    $city = trim($offer->locationCity) !== '' ? $offer->locationCity : 'brak danych';
    $tag = in_array($headingTag, ['h2', 'h3', 'h4'], true) ? $headingTag : 'h3';
    $linkAriaLabel = $name
        .($offer->variant !== '' ? ' ('.$offer->variant.')' : '')
        .', '.$offer->shopName
        .(! $available ? ', niedostępna' : '');
    $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";

    $deliveryTitleParts = [];
    if ($offer->offersShipping()) {
        if ($offer->shippingFreeFromGrosze !== null && $offer->shippingFreeFromGrosze > 0) {
            $deliveryTitleParts[] = 'Wysyłka';
            $deliveryTitleParts[] = 'Darmowa wysyłka od '.$money($offer->shippingFreeFromGrosze);
        } elseif ($offer->minShippingFeeGrosze === 0) {
            $deliveryTitleParts[] = 'Wysyłka';
            $deliveryTitleParts[] = 'Darmowa wysyłka';
        } elseif ($offer->minShippingFeeGrosze !== null) {
            $deliveryTitleParts[] = 'Wysyłka od '.$money($offer->minShippingFeeGrosze);
        } else {
            $deliveryTitleParts[] = 'Wysyłka kurierem';
        }
        if ($offer->offersDelivery()) {
            $deliveryTitleParts[] = 'Dowóz do '.$offer->deliveryRadiusKm.' km od '.$city;
        }
    } elseif ($offer->offersDelivery()) {
        $deliveryTitleParts[] = 'Dowóz do '.$offer->deliveryRadiusKm.' km od '.$city;
        $deliveryTitleParts[] = 'Tylko odbiór i dowóz';
    } else {
        $deliveryTitleParts[] = 'Tylko odbiór i dowóz';
    }
    $deliveryTitle = implode(' · ', $deliveryTitleParts);

    $deliveryShortParts = [];
    if ($offer->offersShipping()) {
        $deliveryShortParts[] = 'Wysyłka kurierem';
    }
    if ($offer->offersDelivery()) {
        $deliveryShortParts[] = 'Dowóz do '.$offer->deliveryRadiusKm.' km';
    }
    if ($deliveryShortParts === []) {
        $deliveryShortParts[] = 'Odbiór osobisty';
    }
    $deliveryText = implode(', ', $deliveryShortParts);
    $deliveryUsesTruck = $offer->offersShipping() || $offer->offersDelivery();

    $validToLabel = $showSellerDetails
        ? \Illuminate\Support\Carbon::instance($offer->validTo)
            ->timezone((string) config('app.display_timezone'))
            ->format('d.m.Y')
        : null;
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
    <div class="offer-card-media">
        @if ($thumbnailUrl !== null && $thumbnailUrl !== '')
            <img
                src="{{ $thumbnailUrl }}"
                alt=""
                width="400"
                height="300"
                loading="lazy"
                decoding="async"
                class="offer-card-img"
                data-offer-img
            >
            <div class="offer-card-placeholder" aria-hidden="true" data-offer-placeholder hidden>
                <x-heroicon-o-photo class="offer-card-placeholder-icon" aria-hidden="true" />
            </div>
        @else
            <div class="offer-card-placeholder" aria-hidden="true" data-offer-placeholder>
                <x-heroicon-o-photo class="offer-card-placeholder-icon" aria-hidden="true" />
            </div>
        @endif

        @if ($featured || $isPromo || ! $available)
            <div class="offer-card-badges">
                @if ($featured)
                    <span class="offer-card-badge offer-card-badge-featured">Promowane</span>
                @endif
                @if ($isPromo)
                    <span class="offer-card-badge offer-card-badge-promo">Promocja</span>
                @endif
                @if (! $available)
                    <span class="offer-card-badge offer-card-badge-unavailable">Niedostępna</span>
                @endif
            </div>
        @endif
    </div>

    <div class="offer-card-content">
        <{{ $tag }} class="offer-card-title">
            <a href="{{ $resolvedHref }}" class="offer-card-link" aria-label="{{ $linkAriaLabel }}">
                <span class="offer-card-title-text">{{ $name }}</span>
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
            >{{ $offer->shopName }}</a><span class="offer-card-seller-sep" aria-hidden="true">, </span><span class="offer-card-city">{{ $city }}</span>
        </p>

        <p class="offer-card-delivery" title="{{ $deliveryTitle }}">
            @if ($deliveryUsesTruck)
                <x-heroicon-o-truck class="offer-card-delivery-icon" aria-hidden="true" />
            @else
                <x-heroicon-o-building-storefront class="offer-card-delivery-icon" aria-hidden="true" />
            @endif
            <span class="offer-card-delivery-text tabular-nums">{{ $deliveryText }}</span>
        </p>

        @if ($showSellerDetails)
            <p class="offer-card-meta">
                @if (trim($offer->locationName) !== '')
                    {{ $offer->locationName }} ({{ $city }})@if (trim($offer->locationAddress) !== ''), {{ $offer->locationAddress }}@endif
                @elseif (trim($offer->locationAddress) !== '')
                    {{ $offer->locationAddress }}, {{ $city }}
                @endif
                @if ($validToLabel !== null)
                    <span class="block">Oferta ważna do {{ $validToLabel }}</span>
                @endif
            </p>
        @endif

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

        <div class="offer-card-footer">
            <div class="offer-card-price">
                <x-offer-price :offer="$offer" />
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
                                variant="primary"
                                class="offer-card-cta w-full"
                                :aria-label="'Dodaj do koszyka: '.$name.', '.$offer->shopName"
                            >
                                <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                                <span class="offer-card-cta-label-short">Do koszyka</span>
                                <span class="offer-card-cta-label-full">Dodaj do koszyka</span>
                            </x-button>
                        </form>
                    @elseif ($guest)
                        <x-button
                            variant="primary"
                            :href="$resolvedLoginUrl"
                            class="offer-card-cta w-full"
                            :aria-label="'Dodaj do koszyka: '.$name.', '.$offer->shopName.', wymaga logowania'"
                        >
                            <x-heroicon-o-shopping-bag class="icon" aria-hidden="true" />
                            <span class="offer-card-cta-label-short">Do koszyka</span>
                            <span class="offer-card-cta-label-full">Dodaj do koszyka</span>
                        </x-button>
                    @endif
                </div>
            @endif
        </div>

        @if ($showSellerDetails)
            <div class="offer-card-above">
                <x-seller-omnibus-card :offer="$offer" />
            </div>
        @endif

        @if ($reason !== null && $reason !== '')
            <p class="offer-card-reason">{{ $reason }}</p>
        @endif

        @if (count($evidence) > 0)
            <div class="offer-card-above offer-card-why">
                <x-why :evidence="$evidence" />
            </div>
        @endif
    </div>
</li>
