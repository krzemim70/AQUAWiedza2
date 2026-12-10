@props([
    'items' => [],
    'title',
    'subtitle' => null,
    'headingId',
    'sectionKey',
    'canCart' => false,
    'guest' => false,
    'loginUrl' => null,
])

@if ($items !== [])
    <section class="mt-8 border-t border-line pt-8" aria-labelledby="{{ $headingId }}" data-recommendation-section="{{ $sectionKey }}">
        <div class="mb-4">
            <h2 id="{{ $headingId }}" class="!mb-1">{{ $title }}</h2>
            @if ($subtitle !== null && $subtitle !== '')
                <p class="!mb-0 text-sm text-text-2">{{ $subtitle }}</p>
            @endif
        </div>

        <ul class="offer-card-grid">
            @foreach ($items as $item)
                @php
                    $record = $item['record'];
                    $offer = $item['offer'];
                    $thumb = $item['thumbnailUrl'];
                    $recordUrl = route('catalog.show', [$record->area->value, $record->id]);
                @endphp

                @if ($offer !== null)
                    <x-offer-card
                        :offer="$offer"
                        :name="$record->name"
                        :thumbnail-url="$thumb"
                        :thumbnail-is-fallback="$item['thumbnailIsFallback'] ?? false"
                        :can-cart="$canCart"
                        :guest="$guest"
                        :login-url="$loginUrl"
                        heading-tag="h3"
                        :reason="$record->reason"
                        :evidence="$record->evidence"
                    />
                @else
                    <li class="card offer-card" data-recommendation-card="{{ $record->id }}">
                        <div class="offer-card-media">
                            @if ($thumb !== null && $thumb !== '')
                                <img
                                    src="{{ $thumb }}"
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
                        </div>

                        <div class="offer-card-content">
                            <h3 class="offer-card-title">
                                <a href="{{ $recordUrl }}" class="offer-card-link">
                                    <span class="offer-card-title-text">{{ $record->name }}</span>
                                </a>
                            </h3>

                            @if ($record->latinName !== null && $record->latinName !== '')
                                <p class="offer-card-variant latin-name" lang="la">{{ $record->latinName }}</p>
                            @endif

                            <p class="offer-card-meta">Brak ofert w sklepach</p>
                            <p class="offer-card-reason">{{ $record->reason }}</p>

                            @if ($record->evidence !== [])
                                <div class="offer-card-above offer-card-why">
                                    <x-why :evidence="$record->evidence" />
                                </div>
                            @endif
                        </div>
                    </li>
                @endif
            @endforeach
        </ul>
    </section>
@endif
