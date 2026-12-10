@php
    $faunaSpecRows = \App\View\CatalogDetails::faunaSpecs($spec ?? null);
@endphp
<div class="mt-4">
    <dl class="advisor-parameters">
        @foreach ($faunaSpecRows as $specLabel => $specValue)
            <div class="rounded-lg bg-tint px-3 py-2 text-sm">
                <dt class="text-muted">{{ $specLabel }}</dt>
                <dd class="font-semibold">{{ $specValue }}</dd>
            </div>
        @endforeach
    </dl>
    @if (($spec ?? null) !== null)
        <p class="mt-2 text-xs text-muted">
            Źródło danych: {{ $spec->sourceKind->label() }}@if ($spec->sourceRef) ({{ $spec->sourceRef }})@endif
        </p>
    @endif
</div>
