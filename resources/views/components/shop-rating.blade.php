@props(['average', 'count', 'shopId' => null, 'shopName' => null])

<div class="text-sm text-muted">
    @if ($average === null)
        <span>Za mało opinii</span>
    @else
        @php($formattedAverage = number_format($average, 1, ',', "\u{00A0}"))
        <span class="inline-flex flex-wrap items-center gap-1 font-semibold text-ink tabular-nums">
            <x-heroicon-s-star class="icon" aria-hidden="true" />
            <span aria-hidden="true">{{ $formattedAverage }} ({{ $count }})</span>
            <span class="sr-only">Średnia ocena sklepu {{ $formattedAverage }} z 5 (liczba opinii {{ $count }})</span>
        </span>
    @endif
    <span class="block">Opinie wyłącznie po odebranym zamówieniu.</span>
    @if ($shopId !== null)
        <a href="{{ route('shops.reviews.index', $shopId) }}" class="inline-flex min-h-11 items-center underline"
            aria-label="Zobacz opinie o sklepie {{ $shopName }}">Zobacz opinie</a>
    @endif
</div>
