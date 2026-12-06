<div>
    <h1>Kalkulator Redfielda</h1>
    <p>Stosunek azotu do fosforu (N:P) w wodzie na podstawie stężeń NO₃ i PO₄. Wynik nie zapisuje pomiaru.</p>

    @if ($tanks->isNotEmpty())
        <form wire:submit="prefill" wire:loading.attr="aria-busy" wire:target="prefill">
            <x-field name="tank" label="Wczytaj ostatni pomiar ze zbiornika (opcjonalnie)" as="select">
                <option value="">Wybierz zbiornik</option>
                @foreach ($tanks as $item)
                    <option value="{{ $item->id }}">{{ $item->name }}</option>
                @endforeach
            </x-field>
            <x-button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="prefill">
                <span wire:loading.remove wire:target="prefill">Wczytaj ostatni pomiar</span>
                <span wire:loading.inline wire:target="prefill" aria-busy="true">Wczytywanie…</span>
            </x-button>
            @if ($notice !== '')
                <x-alert type="info" role="status">{{ $notice }}</x-alert>
            @endif
        </form>
    @endif

    <form wire:submit="calculate" wire:loading.attr="aria-busy" wire:target="calculate">
        <x-field name="no3" label="NO₃ (mg/l)" type="text" inputmode="decimal" required />
        <x-field name="po4" label="PO₄ (mg/l)" type="text" inputmode="decimal" required />
        <x-button type="submit" wire:loading.attr="disabled" wire:target="calculate">
            <span wire:loading.remove wire:target="calculate">Oblicz stosunek N:P</span>
            <span wire:loading.inline wire:target="calculate" aria-busy="true">Obliczanie…</span>
        </x-button>
    </form>

    @if ($result)
        <section aria-labelledby="redfield-result" role="status">
            <h2 id="redfield-result">Wynik: {{ $result['zone'] }}</h2>
            <p data-signal="{{ $result['signal'] }}">{{ $result['message'] }}</p>
            <dl>
                <dt>Stosunek molowy N:P</dt>
                <dd class="tabular-nums">{{ number_format($result['molar'], 2, ',', '') }}</dd>
                <dt>Stosunek masowy NO₃:PO₄</dt>
                <dd class="tabular-nums">{{ number_format($result['mass'], 2, ',', '') }}</dd>
            </dl>
        </section>
    @endif
</div>
