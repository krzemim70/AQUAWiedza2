<div class="space-y-6">
    <div>
        <h3>Najbliższe przypomnienia</h3>
        @error('form')
            <x-alert type="error" role="alert">{{ $message }}</x-alert>
        @enderror
        @forelse ($occurrences as $occurrence)
            <article wire:key="occ-{{ $occurrence->id }}">
                <p>
                    <time datetime="{{ $occurrence->due_on->toDateString() }}">{{ $occurrence->due_on->format('d.m.Y') }}</time>: {{ $occurrence->reminder->title() }}
                    @if ($occurrence->reminder->interval_days)
                        (co {{ $occurrence->reminder->interval_days }} {{ $occurrence->reminder->interval_days === 1 ? 'dzień' : 'dni' }})
                    @endif
                    @if ($occurrence->due_on->toDateString() < $today)
                        <strong>zaległe</strong>
                    @endif
                </p>
                <div class="mt-3 flex flex-wrap gap-3">
                    <x-button type="button" variant="secondary" wire:click="complete({{ $occurrence->id }})" wire:loading.attr="disabled" wire:target="complete({{ $occurrence->id }})">
                        <span wire:loading.remove wire:target="complete({{ $occurrence->id }})">Oznacz jako wykonane</span>
                        <span wire:loading.inline wire:target="complete({{ $occurrence->id }})" aria-busy="true">Zapisywanie…</span>
                    </x-button>
                    <x-button type="button" variant="secondary" wire:click="edit({{ $occurrence->reminder_id }})">Edytuj przypomnienie</x-button>
                    <x-button type="button" variant="secondary" wire:click="cancel({{ $occurrence->reminder_id }})" wire:confirm="Anulować to przypomnienie?">Anuluj przypomnienie</x-button>
                </div>
            </article>
        @empty
            <x-empty-state>
                <h4>Brak nadchodzących przypomnień</h4>
                <p>Dodaj pierwsze przypomnienie w formularzu poniżej, aby pilnować podmian wody i prac serwisowych.</p>
                <x-button variant="secondary" href="#reminder-form-heading">Przejdź do formularza przypomnienia</x-button>
            </x-empty-state>
        @endforelse
    </div>

    <div class="border-t border-line pt-6">
        <h3 id="reminder-form-heading">{{ $editingId === null ? 'Nowe przypomnienie' : 'Edycja przypomnienia' }}</h3>
        <form wire:submit="save" wire:loading.attr="aria-busy" wire:target="save">
            <x-field name="type" label="Rodzaj" as="select" required>
                @foreach ($types as $kind)
                    <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                @endforeach
            </x-field>
            <x-field name="label" label="Nazwa (opcjonalnie)" maxlength="100" />
            <x-field name="due_on" type="date" label="Najbliższy termin" required />
            <x-field name="interval_days" type="number" label="Powtarzaj co (dni, puste = jednorazowe)" min="1" />
            <div class="flex flex-wrap gap-3">
                <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                    <span wire:loading.remove wire:target="save">{{ $editingId === null ? 'Dodaj przypomnienie' : 'Zapisz przypomnienie' }}</span>
                    <span wire:loading.inline wire:target="save" aria-busy="true">Zapisywanie…</span>
                </x-button>
                @if ($editingId !== null)
                    <x-button type="button" variant="secondary" wire:click="cancelEdit">Anuluj edycję</x-button>
                @endif
            </div>
        </form>
    </div>
</div>
