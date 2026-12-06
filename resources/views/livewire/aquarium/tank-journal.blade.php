<div>
    <form wire:submit="save" wire:loading.attr="aria-busy" wire:target="save">
        <x-field name="entry_date" type="date" label="Data" required />
        <x-field name="content" as="textarea" label="Treść wpisu" rows="4" maxlength="5000" required />
        <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
            <span wire:loading.remove wire:target="save">Dodaj wpis</span>
            <span wire:loading.inline wire:target="save" aria-busy="true">Zapisywanie…</span>
        </x-button>
    </form>

    @forelse ($entries as $entry)
        <article wire:key="journal-{{ $entry->id }}">
            <h3><time datetime="{{ $entry->entry_date->toDateString() }}">{{ $entry->entry_date->format('d.m.Y') }}</time></h3>
            <p>{!! nl2br(e($entry->content)) !!}</p>
        </article>
    @empty
        <x-empty-state class="mt-6">
            <h3>Dziennik jest pusty</h3>
            <p>Zapisuj podmiany wody, obserwacje i prace w zbiorniku w formularzu powyżej.</p>
            <x-button variant="secondary" href="#f-content">Przejdź do formularza wpisu</x-button>
        </x-empty-state>
    @endforelse
</div>
