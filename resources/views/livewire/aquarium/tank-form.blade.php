<div>
    <form wire:submit="save" wire:loading.attr="aria-busy" wire:target="save">
        @error('form')
            <x-alert type="error" role="alert">{{ $message }}</x-alert>
        @enderror
        @if ($saved)
            <x-alert type="success" role="status">Zapisano zmiany.</x-alert>
        @endif

        <x-field name="name" label="Nazwa zbiornika" maxlength="100" required />

        <x-field name="size_band" label="Wielkość zbiornika" as="select" required>
            <option value="">Wybierz</option>
            @foreach ($sizes as $size)
                <option value="{{ $size->value }}">{{ $size->label() }}</option>
            @endforeach
        </x-field>

        <x-field name="type" label="Typ akwarium" as="select" required>
            <option value="">Wybierz</option>
            @foreach ($types as $kind)
                <option value="{{ $kind->value }}">{{ $kind->value }}</option>
            @endforeach
        </x-field>

        <x-field name="fish_size_band" label="Preferowana wielkość ryb (opcjonalnie)" as="select">
            <option value="">Dopasuj do zbiornika</option>
            @foreach ($fishSizes as $band)
                <option value="{{ $band->value }}">{{ $band->label() }}</option>
            @endforeach
        </x-field>

        <x-field name="temp_band" label="Preferowana temperatura (opcjonalnie)" as="select">
            <option value="">Bez preferencji</option>
            @foreach ($temps as $band)
                <option value="{{ $band->value }}">{{ $band->label() }}</option>
            @endforeach
        </x-field>

        <x-field name="ph_band" label="Preferowane pH (opcjonalnie)" as="select">
            <option value="">Bez preferencji</option>
            @foreach ($phs as $band)
                <option value="{{ $band->value }}">{{ $band->label() }}</option>
            @endforeach
        </x-field>

        <x-field name="notes" label="Notatka (opcjonalnie)" as="textarea" maxlength="2000" rows="3" />

        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
            <span wire:loading.remove wire:target="save">{{ $tankId === null ? 'Dodaj zbiornik' : 'Zapisz zbiornik' }}</span>
            <span wire:loading.inline wire:target="save" aria-busy="true">Zapisywanie…</span>
        </x-button>
    </form>

    @if ($tankId !== null)
        <form wire:submit="delete" wire:loading.attr="aria-busy" wire:target="delete" class="mt-6 border-t border-line pt-6">
            <x-button type="submit" variant="secondary" wire:loading.attr="disabled" wire:target="delete" wire:confirm="Usunąć zbiornik wraz z obsadą, pomiarami, dziennikiem i przypomnieniami? Tej operacji nie można cofnąć.">
                <span wire:loading.remove wire:target="delete">Usuń zbiornik</span>
                <span wire:loading.inline wire:target="delete" aria-busy="true">Usuwanie…</span>
            </x-button>
        </form>
    @endif
</div>
