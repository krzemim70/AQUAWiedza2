<div class="space-y-6">
    @error('species')
        <x-alert type="error" role="alert">{{ $message }}</x-alert>
    @enderror

    @if ($report)
        @include('aquarium._compatibility-card', ['report' => $report, 'hasStock' => $rows->isNotEmpty()])
    @endif

    @if ($confirm)
        <div class="border-t border-line pt-4" role="status">
            <h3 id="pending-heading">Uwagi przed dodaniem: {{ $confirm['entry']?->name }}</h3>
            <p>Baza wiedzy wskazuje poniższe uwagi dla tego gatunku w Twoim zbiorniku. Decyzja należy do Ciebie.</p>
            @include('aquarium._findings', ['findings' => $confirm['report']->findings])
            <div class="mt-4 flex flex-wrap gap-3">
                <x-button type="button" wire:click="confirmPending" wire:loading.attr="disabled" wire:target="confirmPending">
                    <span wire:loading.remove wire:target="confirmPending">Dodaj mimo to</span>
                    <span wire:loading.inline wire:target="confirmPending" aria-busy="true">Zapisywanie…</span>
                </x-button>
                <x-button type="button" variant="secondary" wire:click="cancelPending">Anuluj</x-button>
            </div>
        </div>
    @endif

    <div class="border-t border-line pt-6">
        <h3>Obsada</h3>
        @forelse ($rows as $item)
            <form wire:submit="changeQuantity({{ $item['row']->id }})" wire:key="livestock-{{ $item['row']->id }}" wire:loading.attr="aria-busy" wire:target="changeQuantity({{ $item['row']->id }})">
                <p>
                    {{ $item['entry']?->name ?? $item['row']->catalog_id }}
                    @if ($item['entry']?->nameLatin)
                        (<span class="latin-name" lang="la">{{ $item['entry']->nameLatin }}</span>)
                    @elseif ($item['entry'] === null)
                        (pozycja wycofana z katalogu)
                    @endif
                    @if ($readOnly)
                        , <span class="tabular-nums">{{ $item['row']->quantity }}&nbsp;szt.</span>
                    @endif
                </p>
                @unless ($readOnly)
                    <label for="qty-{{ $item['row']->id }}">Ilość</label>
                    <input id="qty-{{ $item['row']->id }}" type="number" min="0" max="9999" wire:model="quantities.{{ $item['row']->id }}" placeholder="{{ $item['row']->quantity }}">
                    <div class="mt-3 flex flex-wrap gap-3">
                        <x-button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="changeQuantity({{ $item['row']->id }})">
                            <span wire:loading.remove wire:target="changeQuantity({{ $item['row']->id }})">Zmień ilość</span>
                            <span wire:loading.inline wire:target="changeQuantity({{ $item['row']->id }})" aria-busy="true">Zapisywanie…</span>
                        </x-button>
                        <x-button type="button" variant="secondary" wire:click="remove({{ $item['row']->id }})" wire:loading.attr="disabled" wire:target="remove({{ $item['row']->id }})">
                            <span wire:loading.remove wire:target="remove({{ $item['row']->id }})">Usuń z obsady</span>
                            <span wire:loading.inline wire:target="remove({{ $item['row']->id }})" aria-busy="true">Usuwanie…</span>
                        </x-button>
                    </div>
                @endunless
            </form>
        @empty
            <x-empty-state>
                <h4>Obsada jest pusta</h4>
                <p>Wyszukaj rybę, bezkręgowca lub roślinę w katalogu poniżej, aby dodać pierwszą pozycję do zbiornika.</p>
                <x-button variant="secondary" href="#livestock-phrase">Wyszukaj gatunek</x-button>
            </x-empty-state>
        @endforelse
    </div>

    <div class="border-t border-line pt-6">
        <h3>Dodaj gatunek</h3>
        @if ($readOnly)
            <x-alert type="info" role="status">{{ $readOnlyMessage }}</x-alert>
        @else
            <div class="field">
                <label for="livestock-phrase">Szukaj ryby, bezkręgowca lub rośliny</label>
                <input id="livestock-phrase" type="search" wire:model.live.debounce.300ms="phrase" autocomplete="off">
            </div>
            <div class="field">
                <label for="livestock-quantity">Ilość</label>
                <input id="livestock-quantity" type="number" min="1" max="9999" wire:model="quantity">
                @error('quantity')
                    <p role="alert">{{ $message }}</p>
                @enderror
            </div>
            @if ($phrase !== '')
                <ul aria-label="Wyniki wyszukiwania">
                    @forelse ($results as $entry)
                        <li wire:key="result-{{ $entry->area->value }}-{{ $entry->id }}">
                            <span>{{ $entry->name }} @if ($entry->nameLatin)(<span class="latin-name" lang="la">{{ $entry->nameLatin }}</span>)@endif</span>
                            <x-button type="button" variant="secondary" wire:click="add('{{ $entry->area->value }}', '{{ $entry->id }}')" wire:loading.attr="disabled" wire:target="add('{{ $entry->area->value }}', '{{ $entry->id }}')" :aria-label="'Dodaj gatunek: '.$entry->name">
                                <span wire:loading.remove wire:target="add('{{ $entry->area->value }}', '{{ $entry->id }}')">Dodaj gatunek</span>
                                <span wire:loading.inline wire:target="add('{{ $entry->area->value }}', '{{ $entry->id }}')" aria-busy="true">Zapisywanie…</span>
                            </x-button>
                        </li>
                    @empty
                        <li>Brak wyników (wpisz co najmniej kilka liter nazwy).</li>
                    @endforelse
                </ul>
            @endif
        @endif
    </div>
</div>
