<div>
    <h1>Moje akwarium</h1>

    @if (session('status'))
        <x-alert type="success" role="status">{{ session('status') }}</x-alert>
    @endif

    @include('account._pro-trial', ['proTrial' => $proTrial, 'tier' => $tier])

    <section aria-labelledby="tanks-heading">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="tanks-heading" class="!mb-0">Moje zbiorniki</h2>
            @if ($tanks->isNotEmpty() && $canQuickMeasure)
                <x-button :variant="$canAdd ? 'secondary' : 'primary'" :href="route('aquarium.quick-measurement')">Szybki pomiar</x-button>
            @endif
        </div>
        @forelse ($tanks as $tank)
            <article>
                <h3>
                    <a class="inline-flex min-h-11 items-center" href="{{ route('aquarium.tank', $tank->id) }}">{{ $tank->name }}</a>
                    @if (in_array($tank->id, $readOnlyTankIds, true))
                        <span class="ml-2 inline-block rounded border border-line bg-tint px-2 py-0.5 text-xs font-medium text-muted">Tylko do odczytu</span>
                    @endif
                </h3>
                <p class="tabular-nums">{{ $tank->type->value }}, {{ $tank->size_band?->label() ?? 'bez wielkości' }}@if ($tank->volume_liters !== null) ({{ $tank->volume_liters }}&nbsp;l)@elseif ($tank->size_band) (ok. {{ $tank->volumeLiters() }}&nbsp;l)@endif</p>
                @if (in_array($tank->id, $readOnlyTankIds, true))
                    <p class="text-sm text-muted">{{ $tankReadOnlyMessage }}</p>
                @endif
                <x-button variant="secondary" :href="route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'wyposazenie'])"
                    :aria-label="'Wyposażenie zbiornika '.$tank->name">Wyposażenie</x-button>
            </article>
        @empty
            <x-empty-state class="mt-4">
                <h3>Nie masz jeszcze żadnego zbiornika</h3>
                <p>Dodaj pierwsze akwarium poniżej w 3 polach, aby zapisywać obsadę, pomiary i przypomnienia.</p>
                @if ($canAdd)
                    <x-button variant="secondary" href="#add-heading">Dodaj pierwsze akwarium</x-button>
                @endif
            </x-empty-state>
        @endforelse
    </section>

    @if ($tanks->isEmpty())
        <section id="dodaj-zbiornik" aria-labelledby="add-heading">
            <h2 id="add-heading">Dodaj zbiornik</h2>
            @if ($canAdd)
                <livewire:aquarium.tank-form :prefill="$prefill" />
            @else
                <p>{{ $addMessage }}</p>
            @endif
        </section>
    @endif

    @if ($upcoming !== null)
        <section aria-labelledby="upcoming-heading">
            <h2 id="upcoming-heading">Najbliższe przypomnienia</h2>
            @forelse ($upcoming as $occurrence)
                <p>
                    <time datetime="{{ $occurrence->due_on->toDateString() }}">{{ $occurrence->due_on->format('d.m.Y') }}</time>: {{ $occurrence->reminder->title() }}
                    (<a href="{{ route('aquarium.tank', ['tank' => $occurrence->reminder->tank_id, 'karta' => 'przypomnienia']) }}">{{ $occurrence->reminder->tank->name }}</a>)
                </p>
            @empty
                <x-empty-state class="mt-4">
                    <h3>Brak nadchodzących przypomnień</h3>
                    <p>Nie masz zaległych ani zaplanowanych czynności w najbliższym czasie.</p>
                    @if ($tanks->isNotEmpty())
                        <x-button variant="secondary" :href="route('aquarium.tank', ['tank' => $tanks->first()->id, 'karta' => 'przypomnienia'])">Przejdź do przypomnień</x-button>
                    @endif
                </x-empty-state>
            @endforelse
        </section>
    @endif

    @if ($canPlan)
        <section aria-labelledby="plans-heading">
            <h2 id="plans-heading">Plan nowego akwarium</h2>
            <p>Zaplanuj zbiornik, porównaj gatunki według katalogu i zobacz oferty sklepów z okolicy.</p>
            <div class="flex flex-wrap gap-3">
                <x-button variant="secondary" :href="route('creator.show')">Otwórz interaktywny kreator</x-button>
                <x-button variant="secondary" :href="route('plans.index')">Twoje zapisane plany</x-button>
            </div>
        </section>
    @endif

    @if ($tanks->isNotEmpty())
        <section id="dodaj-zbiornik" aria-labelledby="add-heading">
            <h2 id="add-heading">Dodaj zbiornik</h2>
            @if ($canAdd)
                <livewire:aquarium.tank-form :prefill="$prefill" />
            @else
                <p>{{ $addMessage }}</p>
            @endif
        </section>
    @endif
</div>
