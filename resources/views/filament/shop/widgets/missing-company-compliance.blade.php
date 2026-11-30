<x-filament-widgets::widget>
    @if ($missing !== [])
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning">
            <x-slot name="heading">Uzupełnij dane firmy i oświadczenia</x-slot>
            <p>Brakujące elementy: {{ implode(', ', $missing) }}. Pełne dane sprzedawcy i oświadczenia są wymagane dla zgodności prawnej sklepu.</p>
            @if ($url)
                <p><a href="{{ $url }}" class="fi-link">Przejdź do danych firmy i oświadczeń</a></p>
            @else
                <p>Poproś właściciela sklepu o uzupełnienie danych firmy i oświadczeń.</p>
            @endif
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
