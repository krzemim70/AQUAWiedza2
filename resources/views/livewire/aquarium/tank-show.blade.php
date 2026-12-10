<div>
    <p><a class="inline-flex min-h-11 items-center" href="{{ route('aquarium.index') }}">&larr; Moje zbiorniki</a></p>
    <h1>{{ $tank->name }}</h1>
    <p class="tabular-nums">{{ $tank->type->value }}, {{ $tank->size_band?->label() ?? 'bez wielkości' }}@if ($tank->volume_liters !== null) ({{ $tank->volume_liters }}&nbsp;l)@elseif ($tank->size_band) (ok. {{ $tank->volumeLiters() }}&nbsp;l)@endif</p>
    @unless ($tank->size_band)
        <p role="alert" class="flex items-start gap-2">
            <x-heroicon-o-exclamation-triangle class="icon mt-1 shrink-0" aria-hidden="true" />
            <span><strong>Uwaga: wybierz wielkość zbiornika.</strong> Bez niej doradca nie dobierze ryb. <a href="{{ route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'zbiornik']) }}">Przejdź do edycji</a></span>
        </p>
    @endunless
    @if ($tankReadOnly)
        <x-alert type="info" role="status">
            <p class="!mt-0">{{ $tankReadOnlyMessage }}</p>
            @if ($proTrial->canStart)
                <form method="POST" action="{{ route('account.pro-trial.start') }}" class="mt-3 !mb-0">
                    @csrf
                    <x-button type="submit" class="min-h-11">
                        Rozpocznij {{ $proTrial->trialDays }}-dniowy okres próbny Pro bez karty
                    </x-button>
                </form>
            @endif
        </x-alert>
    @endif
    <p><a class="inline-flex min-h-11 items-center" href="{{ route('advisor.tank', ['tank' => $tank->id]) }}">Dobierz ryby do tego zbiornika</a></p>

    @if ($current === 'zbiornik' && ($justCreated || $isFreshTank))
        <section aria-labelledby="next-step-heading">
            @if ($justCreated)
                <x-alert type="success" role="status" class="mt-0">Zbiornik został dodany.</x-alert>
            @endif
            <h2 id="next-step-heading">Następny krok</h2>
            <p>Dodaj obsadę, aby sprawdzać zgodność gatunków, albo zapisz pierwszy pomiar parametrów wody.</p>
            <div class="flex flex-wrap gap-3">
                <x-button variant="primary" :href="route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'obsada'])">Dodaj obsadę</x-button>
                <x-button variant="secondary" :href="route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'pomiary'])">Zapisz pierwszy pomiar</x-button>
            </div>
        </section>
    @endif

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
            @if ($current === 'zbiornik')
                <livewire:aquarium.tank-form :tank-id="$tank->id" :primary-submit="! $justCreated && ! $isFreshTank" :key="$current.'-'.$tank->id" />
            @else
                <livewire:dynamic-component :is="$tabs[$current]['component']" :tank-id="$tank->id" :key="$current.'-'.$tank->id" />
            @endif
        @else
            <div class="locked-state">
                <x-heroicon-o-lock-closed aria-hidden="true" />
                <p>{{ $tabs[$current]['message'] }}</p>
                <p>Plan Pro odblokowuje dziennik zbiornika, automatyczne podpowiedzi przypomnień, pełną historię z trendami oraz nielimitowane zbiorniki i zapasy.</p>
                @if ($proTrial->canStart)
                    <form method="POST" action="{{ route('account.pro-trial.start') }}" class="mt-3 !mb-0">
                        @csrf
                        <x-button type="submit" class="min-h-11">
                            Wypróbuj Pro przez {{ $proTrial->trialDays }} dni bez karty
                        </x-button>
                    </form>
                @endif
            </div>
        @endif
    </section>
</div>
