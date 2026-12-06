@props([
    'code',
    'area' => null,
    'city' => null,
])
@php
    $request = request();
    $rawBlockedPaths = config('security.csp.no_external_paths', []);
    $blockedPatterns = is_array($rawBlockedPaths)
        ? array_values(array_filter($rawBlockedPaths, is_string(...)))
        : [];
    $isBlockedRoute = ! is_array($rawBlockedPaths)
        || ($blockedPatterns !== [] && $request->is(...$blockedPatterns));

    $slotView = null;
    if (! $isBlockedRoute && is_string($code) && trim($code) !== '') {
        $consentState = app(\App\Domain\Privacy\Contracts\ConsentState::class);
        $resolvedCity = is_string($city) && trim($city) !== ''
            ? $city
            : ($request->user()?->city
                ?? ($consentState->allowsPersonalization($request) ? $request->cookie(\App\Domain\Privacy\Contracts\ConsentState::CITY_COOKIE) : null));
        $resolvedCity = is_string($resolvedCity) && trim($resolvedCity) !== '' ? $resolvedCity : null;

        $slotView = app(\App\Domain\Campaigns\Contracts\AdSlots::class)->resolve(
            code: $code,
            area: $area,
            city: $resolvedCity,
            marketingAllowed: $consentState->allowsMarketing($request),
        );
    }
@endphp
@if ($slotView !== null)
    <aside
        {{ $attributes->merge([
            'class' => 'ad-slot',
            'aria-label' => 'Reklama',
            'data-ad-slot' => $slotView->slotCode,
            'data-ad-kind' => $slotView->kind,
        ]) }}
    >
        <p class="ad-slot-label">Reklama</p>
        @if ($slotView->isBanner())
            <a
                href="{{ $slotView->targetUrl }}"
                class="ad-slot-link"
                rel="sponsored noopener"
            >
                <img
                    src="{{ $slotView->imageUrl }}"
                    alt="{{ $slotView->altText }}"
                    width="{{ $slotView->imageWidth }}"
                    height="{{ $slotView->imageHeight }}"
                    loading="lazy"
                    decoding="async"
                    class="ad-slot-image"
                >
            </a>
        @elseif ($slotView->isExternal() && $slotView->externalHtml !== null)
            <div class="ad-slot-external" @if ($slotView->externalProvider) data-ad-provider="{{ $slotView->externalProvider }}" @endif>
                {!! $slotView->externalHtml !!}
            </div>
        @endif
    </aside>
@endif
