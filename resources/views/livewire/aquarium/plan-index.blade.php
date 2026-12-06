<div>
    <p><a class="inline-flex min-h-11 items-center" href="{{ route('aquarium.index') }}">&larr; Moje akwarium</a></p>
    <h1>Plan nowego akwarium</h1>
    <p>Zapisz wielkość i typ zbiornika oraz gatunki, które rozważasz. Plan porównuje je według danych katalogu, a po zakupie zamienia się w zbiornik z obsadą.</p>

    <section aria-labelledby="plans-heading">
        <h2 id="plans-heading">Twoje plany</h2>
        @forelse ($plans as $plan)
            <div class="border-t border-line py-4 first:border-t-0 first:pt-0" wire:key="plan-{{ $plan->id }}">
                <h3><a class="inline-flex min-h-11 items-center" href="{{ route('plans.show', $plan->id) }}">{{ $plan->name }}</a></h3>
                <p class="tabular-nums">
                    {{ $plan->type->value }}, {{ $plan->size_band->label() }}@if ($plan->liters) ({{ $plan->liters }}&nbsp;l)@endif
                    · pozycji: {{ $plan->items_count }}
                    · {{ $plan->state === \App\Domain\Aquarium\Models\TankPlan::CONVERTED ? 'zamieniony w zbiornik' : 'w przygotowaniu' }}
                </p>
                <x-button type="button" variant="secondary" wire:click="delete({{ $plan->id }})" wire:confirm="Usunąć plan „{{ $plan->name }}”? Zbiornik utworzony z planu zostanie.">Usuń plan</x-button>
            </div>
        @empty
            <x-empty-state>
                <h3>Nie masz jeszcze żadnego planu</h3>
                <p>Utwórz plan poniżej lub skorzystaj z kreatora, aby porównać gatunki według katalogu.</p>
                <x-button variant="secondary" :href="route('creator.show')">Otwórz kreator akwarium</x-button>
            </x-empty-state>
        @endforelse
    </section>

    <section aria-labelledby="new-plan-heading">
        <h2 id="new-plan-heading">Nowy plan</h2>
        <x-alert type="info">
            <p class="m-0">Wolisz dobrać obsadę, rośliny i sprzęt krok po kroku? <a href="{{ route('creator.show') }}">Otwórz kreator nowego akwarium</a></p>
        </x-alert>
        @error('form')
            <x-alert type="error" role="alert">{{ $message }}</x-alert>
        @enderror
        <form wire:submit="create" wire:loading.attr="aria-busy" wire:target="create">
            <x-field name="name" label="Nazwa planu" maxlength="100" required />
            <x-field name="type" label="Typ akwarium" as="select" required>
                <option value="">Wybierz typ</option>
                @foreach ($types as $kind)
                    <option value="{{ $kind->value }}">{{ $kind->value }}</option>
                @endforeach
            </x-field>
            <x-field name="size_band" label="Wielkość zbiornika" as="select" hint="Wymagana, jeśli nie podasz litrażu.">
                <option value="">Wybierz wielkość</option>
                @foreach ($bands as $band)
                    <option value="{{ $band->value }}">{{ $band->label() }}</option>
                @endforeach
            </x-field>
            <x-field name="liters" type="number" label="Litraż (opcjonalnie)" min="1" inputmode="numeric" hint="Po podaniu litrażu wielkość zbiornika wynika z jego progów w katalogu." />
            <x-button type="submit" wire:loading.attr="disabled" wire:target="create">
                <span wire:loading.remove wire:target="create">Utwórz plan</span>
                <span wire:loading.inline wire:target="create" aria-busy="true">Zapisywanie…</span>
            </x-button>
        </form>
    </section>
</div>
