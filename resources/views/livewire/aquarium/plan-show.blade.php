@php($draft = $plan->state === \App\Domain\Aquarium\Models\TankPlan::DRAFT)
<div>
    <p><a class="inline-flex min-h-11 items-center" href="{{ route('plans.index') }}">&larr; Plany</a></p>
    <h1>{{ $plan->name }}</h1>
    @if ($creatorEnabled ?? false)
        <p><a class="inline-flex min-h-11 items-center" href="{{ route('creator.show', ['plan' => $plan->id]) }}">Otwórz w kreatorze akwarium</a></p>
    @endif
    <p>{{ $plan->type->value }}, {{ $plan->size_band->label() }}@if ($plan->liters) ({{ $plan->liters }}&nbsp;l)@endif</p>
    @if ($draft && $readOnly)
        <x-alert type="info" role="status">{{ $readOnlyMessage }}</x-alert>
    @endif
    @error('form')
        <x-alert type="error" role="alert">{{ $message }}</x-alert>
    @enderror
    @error('plan')
        <x-alert type="error" role="alert">{{ $message }}</x-alert>
    @enderror
    @error('equipment')
        <x-alert type="error" role="alert">{{ $message }}</x-alert>
    @enderror

    <section aria-labelledby="items-heading">
        <h2 id="items-heading">Wybrane przez Ciebie pozycje</h2>
        @forelse ($report->lines as $line)
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-line py-3 first:border-t-0" wire:key="line-{{ $line['area']->value }}-{{ $line['id'] }}">
                <p class="!m-0">
                    <a class="inline-flex min-h-11 items-center" href="{{ route('catalog.show', [$line['area']->value, $line['id']]) }}">{{ $line['entry']?->name ?? $line['id'] }}</a>
                    @if ($line['entry']?->nameLatin)(<span class="latin-name" lang="la">{{ $line['entry']->nameLatin }}</span>)@endif
                    , <span class="tabular-nums">{{ $line['quantity'] }}&nbsp;szt.</span>
                </p>
                @if ($draft && ! $readOnly)
                    <x-button type="button" variant="secondary" wire:click="remove('{{ $line['area']->value }}', '{{ $line['id'] }}')" wire:loading.attr="disabled" wire:target="remove('{{ $line['area']->value }}', '{{ $line['id'] }}')" aria-label="Usuń z planu: {{ $line['entry']?->name ?? $line['id'] }}">
                        <span wire:loading.remove wire:target="remove('{{ $line['area']->value }}', '{{ $line['id'] }}')">Usuń z planu</span>
                        <span wire:loading.inline wire:target="remove('{{ $line['area']->value }}', '{{ $line['id'] }}')" aria-busy="true">Usuwanie…</span>
                    </x-button>
                @endif
            </div>
        @empty
            <x-empty-state>
                <h3>Plan nie ma jeszcze gatunków</h3>
                <p>Dodaj ryby, bezkręgowce lub rośliny poniżej, aby porównać wymagania katalogowe i zobaczyć oferty.</p>
                @if ($draft)
                    <x-button variant="secondary" href="#plan-phrase">Wyszukaj gatunek</x-button>
                @endif
            </x-empty-state>
        @endforelse

        @if ($draft && ! $readOnly)
            <div class="mt-6 border-t border-line pt-6">
                <h3>Dodaj gatunek</h3>
                @error('species')
                    <x-alert type="error" role="alert">{{ $message }}</x-alert>
                @enderror
                <div class="field">
                    <label for="plan-phrase">Szukaj ryby, bezkręgowca lub rośliny</label>
                    <input id="plan-phrase" type="search" wire:model.live.debounce.300ms="phrase" autocomplete="off">
                </div>
                <div class="field">
                    <label for="plan-quantity">Ilość</label>
                    <input id="plan-quantity" type="number" min="1" max="9999" wire:model="quantity">
                    @error('quantity')
                        <p role="alert">{{ $message }}</p>
                    @enderror
                </div>
                @if ($phrase !== '')
                    <ul aria-label="Wyniki wyszukiwania" aria-live="polite">
                        @forelse ($results as $entry)
                            <li wire:key="result-{{ $entry->area->value }}-{{ $entry->id }}">
                                <span>{{ $entry->name }} @if ($entry->nameLatin)(<span class="latin-name" lang="la">{{ $entry->nameLatin }}</span>)@endif</span>
                                <x-button type="button" variant="secondary" wire:click="add('{{ $entry->area->value }}', '{{ $entry->id }}')" wire:loading.attr="disabled" wire:target="add('{{ $entry->area->value }}', '{{ $entry->id }}')" aria-label="Dodaj do planu: {{ $entry->name }}">
                                    <span wire:loading.remove wire:target="add('{{ $entry->area->value }}', '{{ $entry->id }}')">Dodaj do planu</span>
                                    <span wire:loading.inline wire:target="add('{{ $entry->area->value }}', '{{ $entry->id }}')" aria-busy="true">Zapisywanie…</span>
                                </x-button>
                            </li>
                        @empty
                            <li>Brak wyników (wpisz co najmniej kilka liter nazwy).</li>
                        @endforelse
                    </ul>
                @endif
            </div>
        @endif
    </section>

    @if ($report->lines !== [])
        <section aria-labelledby="compat-section">
            <h2 id="compat-section">Porównanie z katalogiem</h2>
            @include('aquarium._compatibility-card', ['report' => $report->compatibility, 'hasStock' => true])
        </section>
    @endif

    <section aria-labelledby="equipment-heading">
        <h2 id="equipment-heading">Sprzęt w katalogu do przejrzenia</h2>
        <p>Filtr katalogu: WielkośćAkwarium zawiera „{{ $plan->size_band->label() }}” lub „Wszystkie”, TypAkwarium zawiera „{{ $plan->type->value }}”. To lista rekordów katalogu do przeglądania, a nie ocena, czego potrzebuje zbiornik.</p>
        @if ($report->categories !== [])
            <div class="flex flex-wrap gap-2">
                @foreach ($report->categories as $name => $count)
                    <a class="button button-secondary" href="{{ route('plans.show', ['plan' => $plan->id, 'kategoria' => $name]) }}#equipment-heading" @if ($name === $report->category) aria-current="true" @endif>{{ $name }} ({{ $count }})</a>
                @endforeach
            </div>
        @else
            <p>Brak danych: katalog nie ma sprzętu dla tego pasma i typu.</p>
        @endif
        @if ($report->category !== null)
            <ul class="mt-4" aria-label="Sprzęt: {{ $report->category }}">
                @foreach ($report->equipment as $item)
                    <li><a class="inline-flex min-h-11 items-center" href="{{ route('catalog.show', [$item->area->value, $item->id]) }}">{{ $item->name }}</a>@if (($item->fields['rodzaj'] ?? '') !== '') ({{ $item->fields['rodzaj'] }})@endif</li>
                @endforeach
            </ul>
        @endif
    </section>

    <section aria-labelledby="shopping-heading">
        <h2 id="shopping-heading">Lista zakupów</h2>
        @if ($shopping === null)
            <p>Oferty sklepów są niedostępne dla tego konta.</p>
        @elseif ($report->lines === [])
            <p>Dodaj gatunki do planu, aby zobaczyć oferty.</p>
        @else
            @if ($shopping->city !== null)
                <p>Oferty z okolicy: {{ $shopping->city }}.</p>
            @else
                <p>Pokazujemy oferty ze wszystkich miast. <a href="{{ route('account') }}">Podaj miasto w koncie</a>, aby zawęzić je do okolicy.</p>
            @endif
            @if ($errors->has('qty'))
                <x-alert type="error" role="alert">{{ $errors->first('qty') }}</x-alert>
            @endif
            @foreach ($shopping->groups as $group)
                <div class="mt-4 border-t border-line pt-4">
                    <h3>{{ $group['shop'] }} | {{ $group['location'] }}</h3>
                    <p>{{ $group['address'] }}, {{ $group['city'] }}</p>
                    <div class="table-scroll">
                        <table>
                            <caption class="sr-only">Oferty: {{ $group['shop'] }}, {{ $group['location'] }}</caption>
                            <thead>
                                <tr><th scope="col">Pozycja</th><th scope="col">Wariant</th><th scope="col">W planie</th><th scope="col">Dostępne</th><th scope="col">Cena</th><th scope="col"><span class="sr-only">Koszyk</span></th></tr>
                            </thead>
                            <tbody>
                                @foreach ($group['lines'] as $line)
                                    @php($take = min($line['wanted'], $line['freeQty']))
                                    <tr>
                                        <th scope="row">{{ $line['name'] }}</th>
                                        <td>{{ $line['variant'] !== '' ? $line['variant'] : 'bez wariantu' }}</td>
                                        <td class="tabular-nums">{{ $line['wanted'] }}</td>
                                        <td class="tabular-nums">{{ $line['freeQty'] }}@if ($line['freeQty'] < $line['wanted']) (dostępne {{ $line['freeQty'] }} z {{ $line['wanted'] }})@endif</td>
                                        <td class="tabular-nums"><x-offer-price :offer="$line['offer']" :strong="false" /></td>
                                        <td>
                                            @if ($canCart)
                                                <form method="POST" action="{{ route('cart.add') }}" data-cart-add-form>
                                                    @csrf
                                                    <input type="hidden" name="offer_id" value="{{ $line['offerId'] }}">
                                                    <input type="hidden" name="qty" value="{{ $take }}">
                                                    <x-button type="submit" variant="secondary" :aria-label="'Do koszyka: '.$line['name'].', '.$take.' szt.'">Do koszyka ({{ $take }})</x-button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endforeach
            @if ($shopping->missing !== [])
                <h3 class="mt-6">Pozycje bez ofert</h3>
                <ul>
                    @foreach ($shopping->missing as $item)
                        <li>{{ $item['name'] }} ({{ $item['wanted'] }}&nbsp;szt.): brak ofert w okolicy</li>
                    @endforeach
                </ul>
            @endif
        @endif
    </section>

    <section aria-labelledby="convert-heading">
        <h2 id="convert-heading">Zbiornik z planu</h2>
        @if ($draft)
            <p>Po zakupie zamień plan w zbiornik: przeniesiemy nazwę, typ, wielkość, litraż i obsadę. Plan można zamienić tylko raz.</p>
            <x-button type="button" wire:click="convert" wire:loading.attr="disabled" wire:target="convert" wire:confirm="Utworzyć zbiornik z tego planu?">
                <span wire:loading.remove wire:target="convert">Utwórz akwarium z planu</span>
                <span wire:loading.inline wire:target="convert" aria-busy="true">Zapisywanie…</span>
            </x-button>
        @elseif ($tank)
            <p>Plan został zamieniony w zbiornik. <a href="{{ route('aquarium.tank', $tank) }}">Przejdź do zbiornika</a></p>
        @else
            <p>Plan został zamieniony w zbiornik, który został usunięty.</p>
        @endif
    </section>
</div>
