<div>
    <p><a class="inline-flex min-h-11 items-center" href="{{ route('aquarium.index') }}">&larr; Moje zbiorniki</a></p>
    <h1>{{ $tank->name }}</h1>
    <p>{{ $tank->type->value }}, {{ $tank->size_band?->label() ?? 'bez wielkości' }}@if ($tank->size_band) (ok. {{ $tank->volumeLiters() }}&nbsp;l)@endif</p>
    @unless ($tank->size_band)
        <p role="alert" class="flex items-start gap-2">
            <x-heroicon-o-exclamation-triangle class="icon mt-1 shrink-0" aria-hidden="true" />
            <span><strong>Uwaga: wybierz wielkość zbiornika.</strong> Bez niej doradca nie dobierze ryb. <a href="{{ route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'zbiornik']) }}">Przejdź do edycji</a></span>
        </p>
    @endunless
    <p><a class="inline-flex min-h-11 items-center" href="{{ route('advisor.tank', ['tank' => $tank->id]) }}">Dobierz ryby do tego zbiornika</a></p>

    <div class="tabs">
        <ul role="tablist" aria-label="Sekcje zbiornika">
            @foreach ($tabs as $key => $item)
                <li role="presentation">
                    <button
                        type="button"
                        id="tab-{{ $key }}"
                        role="tab"
                        aria-selected="{{ $key === $current ? 'true' : 'false' }}"
                        aria-controls="tank-tabpanel"
                        @if ($key === $current) aria-current="page" @endif
                        wire:click="$set('tab', '{{ $key }}')"
                    >
                        {{ $item['label'] }}@unless ($item['allowed']) (Fishroom)@endunless
                    </button>
                </li>
            @endforeach
        </ul>
    </div>

    <section id="tank-tabpanel" class="panel" role="tabpanel" aria-labelledby="tab-{{ $current }}">
        <h2 id="tab-heading">{{ $tabs[$current]['label'] }}</h2>
        @if ($tabs[$current]['allowed'])
            <livewire:dynamic-component :is="$tabs[$current]['component']" :tank-id="$tank->id" :key="$current.'-'.$tank->id" />
        @else
            <div class="locked-state">
                <x-heroicon-o-lock-closed aria-hidden="true" />
                <p>{{ $tabs[$current]['message'] }}</p>
                <p>Historia parametrów, dziennik i przypomnienia dla wielu zbiorników są dostępne w planie Fishroom.</p>
            </div>
        @endif
    </section>
</div>
