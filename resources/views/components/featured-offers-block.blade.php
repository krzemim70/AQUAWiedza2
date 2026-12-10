@props([
    'groups',
    'title' => 'Promowane oferty',
    'headingId' => 'featured-offers-title',
    'canCart' => false,
    'guest' => false,
    'loginUrl' => null,
    'cardHeadingTag' => 'h4',
])

@if ($groups !== null && ! $groups->isEmpty())
    <section {{ $attributes->class(['featured-offers-block']) }} aria-labelledby="{{ $headingId }}" data-featured-offers>
        <div class="featured-offers-header">
            <div class="featured-offers-title-wrap">
                <span class="featured-offers-pill">Promowane</span>
                <h2 id="{{ $headingId }}" class="!mb-0">{{ $title }}</h2>
            </div>
            <a href="{{ route('page', 'zasady-plasowania') }}" class="featured-offers-why-link">
                Dlaczego to widzę?
            </a>
        </div>

        <div class="featured-offers-groups">
            @if ($groups->withDelivery !== [])
                <div class="featured-offers-group" data-featured-group="delivery">
                    <div class="featured-offers-group-head">
                        <h3 class="featured-offers-group-title">Z dostawą do Ciebie</h3>
                        <p class="featured-offers-group-note">
                            @if ($groups->city !== null)
                                Wysyłka kurierem lub dowóz lokalny dla miasta: {{ $groups->city }}.
                            @else
                                Oferty z wysyłką kurierską na terenie całej Polski.
                            @endif
                        </p>
                    </div>
                    <ul class="offer-card-grid">
                        @foreach ($groups->withDelivery as $card)
                            <x-offer-card
                                :offer="$card->offer"
                                :name="$card->recordName"
                                :thumbnail-url="$card->thumbnailUrl"
                                :thumbnail-is-fallback="$card->thumbnailIsFallback"
                                :can-cart="$canCart"
                                :guest="$guest"
                                :login-url="$loginUrl"
                                :heading-tag="$cardHeadingTag"
                                :featured="true"
                            />
                        @endforeach
                    </ul>
                </div>
            @endif

            @if ($groups->nearbyLocal !== [])
                <div class="featured-offers-group" data-featured-group="nearby">
                    <div class="featured-offers-group-head">
                        <h3 class="featured-offers-group-title">Ze sklepów w okolicy</h3>
                        <p class="featured-offers-group-note">
                            @if ($groups->city !== null)
                                Oferty z odbiorem osobistym ze sklepów w mieście {{ $groups->city }} lub do {{ $groups->nearbyRadiusKm }} km.
                            @else
                                Oferty z odbiorem osobistym ze sklepów w całej Polsce.
                            @endif
                        </p>
                    </div>
                    <ul class="offer-card-grid">
                        @foreach ($groups->nearbyLocal as $card)
                            <x-offer-card
                                :offer="$card->offer"
                                :name="$card->recordName"
                                :thumbnail-url="$card->thumbnailUrl"
                                :thumbnail-is-fallback="$card->thumbnailIsFallback"
                                :can-cart="$canCart"
                                :guest="$guest"
                                :login-url="$loginUrl"
                                :heading-tag="$cardHeadingTag"
                                :featured="true"
                            />
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
    </section>
@endif
