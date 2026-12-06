<div>
    <p>Podpowiadamy rodzaj przypomnienia tylko wtedy, gdy opis rekordu z Twojej obsady lub sprzętu mówi o tej czynności. Katalog nie podaje terminów ani interwałów, więc ustalasz je sam w formularzu.</p>
    @forelse ($hints as $hint)
        <div class="border-t border-line py-4" wire:key="hint-{{ $hint->type->value }}">
            <h3>{{ $hint->type->label() }}</h3>
            <ul>
                @foreach ($hint->sources as $source)
                    <li>
                        {{ $source['name'] }}
                        <x-why :evidence="[$source['evidence']]" />
                    </li>
                @endforeach
            </ul>
            <x-button :href="route('aquarium.tank', ['tank' => $tankId, 'karta' => 'przypomnienia', 'typ' => $hint->type->value])" variant="secondary" :aria-label="'Dodaj przypomnienie: '.$hint->type->label()">Dodaj przypomnienie</x-button>
        </div>
    @empty
        <x-empty-state class="mt-4">
            <h3>Brak podpowiedzi</h3>
            <p>Żaden rekord obsady ani sprzętu tego zbiornika nie podaje czynności do przypomnienia. Własne przypomnienie dodasz w zakładce „Przypomnienia”.</p>
            <x-button variant="secondary" :href="route('aquarium.tank', ['tank' => $tankId, 'karta' => 'przypomnienia'])">Przejdź do przypomnień</x-button>
        </x-empty-state>
    @endforelse
</div>
