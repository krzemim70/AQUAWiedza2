@props(['offer'])

@php
    $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
@endphp

@if ($offer->offersShipping())
    <span class="inline-flex items-center rounded-md border border-aqua bg-aqua-50 px-2 py-0.5 text-xs font-medium text-aqua-700">
        Wysyłka
    </span>
    @if ($offer->shippingFreeFromGrosze !== null && $offer->shippingFreeFromGrosze > 0)
        <span class="inline-flex items-center rounded-md border border-line bg-tint px-2 py-0.5 text-xs font-medium text-text-2 tabular-nums">
            Darmowa wysyłka od {{ $money($offer->shippingFreeFromGrosze) }}
        </span>
    @elseif ($offer->minShippingFeeGrosze === 0)
        <span class="inline-flex items-center rounded-md border border-success-border bg-success-bg px-2 py-0.5 text-xs font-medium text-success">
            Darmowa wysyłka
        </span>
    @endif
@else
    <span class="inline-flex items-center rounded-md border border-line bg-tint px-2 py-0.5 text-xs font-medium text-text-2">
        Tylko odbiór i dowóz
    </span>
@endif
