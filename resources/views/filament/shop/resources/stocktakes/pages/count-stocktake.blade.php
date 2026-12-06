@push('styles')
    <style>
        .st-wrap {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.25rem;
            min-width: 0;
        }
        .st-card {
            background: #fff;
            border: 1px solid #e3e9e7;
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem;
        }
        .st-kpis {
            display: grid;
            gap: .85rem;
            grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr));
        }
        .st-kpi {
            background: #fff;
            border: 1px solid #e3e9e7;
            border-radius: 1rem;
            display: grid;
            gap: .2rem;
            padding: .9rem 1.1rem;
        }
        .st-kpi-label {
            color: #566360;
            font-size: .8rem;
        }
        .st-kpi-val {
            font-size: 1.25rem;
            font-weight: 700;
        }
        .st-kpi-sub {
            color: #566360;
            font-size: .78rem;
        }
        .st-row {
            align-items: flex-end;
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
        }
        .st-field {
            display: grid;
            flex: 1 1 15rem;
            gap: .35rem;
            min-width: 0;
        }
        .st-field label {
            font-size: .875rem;
            font-weight: 600;
        }
        .st-input {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            width: 100%;
        }
        .st-qty-input {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .5rem;
            min-height: 2.75rem;
            padding: .35rem .5rem;
            text-align: right;
            width: 5.25rem;
        }
        .st-note-input {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .5rem;
            min-height: 2.75rem;
            padding: .35rem .6rem;
            width: 100%;
            min-width: 8rem;
        }
        .st-btn {
            align-items: center;
            background: #14201f;
            border: 1px solid transparent;
            border-radius: 999px;
            color: #fff;
            cursor: pointer;
            display: inline-flex;
            font-size: .875rem;
            font-weight: 600;
            gap: .4rem;
            justify-content: center;
            min-height: 2.75rem;
            min-width: 2.75rem;
            padding: .5rem 1.1rem;
            text-decoration: none;
        }
        .st-btn-secondary {
            background: #fff;
            border-color: #566360;
            color: #14201f;
        }
        .st-btn-step {
            background: #fff;
            border-color: #566360;
            color: #14201f;
            padding: .4rem .75rem;
        }
        .st-btn:disabled {
            cursor: not-allowed;
            opacity: .5;
        }
        .st-alert {
            border: 1px solid #cfd8d5;
            border-radius: .75rem;
            padding: .85rem 1rem;
        }
        .st-alert--info {
            background: #f3f8f6;
            border-color: #176b68;
        }
        .st-alert--warn {
            background: #fffbeb;
            border-color: #b45309;
        }
        .st-alert--error {
            background: #fef2f2;
            border-color: #943432;
            color: #943432;
        }
        .st-camera-panel {
            background: #0b2523;
            border-radius: .85rem;
            color: #fff;
            display: grid;
            gap: .75rem;
            padding: 1rem;
        }
        .st-camera-video {
            aspect-ratio: 16 / 9;
            background: #000;
            border-radius: .65rem;
            max-height: 20rem;
            object-fit: cover;
            width: 100%;
        }
        .st-tiles {
            display: grid;
            gap: .65rem;
            grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr));
        }
        .st-tile {
            align-items: start;
            background: #f3f8f6;
            border: 1px solid #cfd8d5;
            border-radius: .75rem;
            cursor: pointer;
            display: grid;
            gap: .25rem;
            min-height: 3.5rem;
            padding: .7rem .8rem;
            text-align: left;
            width: 100%;
        }
        .st-tile:hover {
            border-color: #176b68;
        }
        .st-checkbox-label {
            align-items: center;
            cursor: pointer;
            display: inline-flex;
            font-size: .875rem;
            font-weight: 600;
            gap: .5rem;
            min-height: 2.75rem;
            padding: .25rem .5rem;
        }
        .st-checkbox-label input {
            height: 1.25rem;
            width: 1.25rem;
        }
        .st-table-wrap {
            overflow-x: auto;
        }
        .st-table {
            border-collapse: collapse;
            width: 100%;
        }
        .st-table th, .st-table td {
            border-bottom: 1px solid #e3e9e7;
            font-size: .875rem;
            padding: .6rem .45rem;
            text-align: left;
            vertical-align: middle;
        }
        .st-table th.num, .st-table td.num {
            text-align: right;
            white-space: nowrap;
        }
        .st-row-touched {
            background: #f3f8f6;
        }
        .st-diff-neg {
            color: #943432;
            font-weight: 700;
        }
        .st-diff-pos {
            color: #176b68;
            font-weight: 700;
        }
        .st-qty-group {
            align-items: center;
            display: inline-flex;
            gap: .35rem;
        }
        .st-meta {
            color: #566360;
            font-size: .8rem;
        }
        .st-wrap :focus-visible {
            outline: 3px solid #2f8f88;
            outline-offset: 2px;
        }
    </style>
@endpush

@php
    $viteHot = \Illuminate\Support\Facades\Vite::isRunningHot();
    $manifestPath = public_path('build/manifest.json');
    $hasBuiltScanner = false;
    if (! $viteHot && is_file($manifestPath)) {
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $hasBuiltScanner = is_array($manifest) && array_key_exists('resources/js/barcode-scanner.js', $manifest);
    }
@endphp

@if ($viteHot || $hasBuiltScanner)
    @vite(['resources/js/barcode-scanner.js'])
@endif

<x-filament-panels::page>
    <div
        class="st-wrap"
        x-data
        x-on:stocktake-focus-input.window="$nextTick(() => { const el = document.getElementById('stocktake-scan-input'); if (el) { el.focus(); } })"
    >
        <div class="st-alert st-alert--warn" role="note">
            <strong>{{ $disclaimer }}</strong>
            Arkusz można w każdej chwili wydrukować (HTML/PDF) lub pobrać jako CSV dla biura rachunkowego.
        </div>

        @if (! $canWrite && $writeDecision !== null)
            <div class="st-alert st-alert--info" role="status" aria-live="polite">
                <strong>Tryb tylko do odczytu:</strong> {{ $writeDecision->message }}
                @if ($writeDecision->reason === 'dpa_required')
                    <a class="underline font-semibold" href="{{ $dpaUrl }}">Przejdź do umowy powierzenia RODO</a>
                @endif
            </div>
        @endif

        <section class="st-kpis" aria-label="Postęp i wycena spisu z natury">
            <div class="st-kpi">
                <span class="st-kpi-label">Postęp liczenia</span>
                <span class="st-kpi-val">{{ $totals['counted_items_count'] }} / {{ $totals['items_count'] }}</span>
                <span class="st-kpi-sub">Niepoliczone: {{ $totals['uncounted_items_count'] }}</span>
            </div>
            <div class="st-kpi">
                <span class="st-kpi-label">Pozycje z różnicą</span>
                <span class="st-kpi-val">{{ $totals['diff_items_count'] }}</span>
                <span class="st-kpi-sub">Bilans sztuk: {{ $totals['diff_qty'] === 0 ? '0' : sprintf('%+d', $totals['diff_qty']) }}</span>
            </div>
            <div class="st-kpi">
                <span class="st-kpi-label">Wartość policzonych netto</span>
                <span class="st-kpi-val">{{ \App\Filament\Shop\Support::money($totals['valuation_net_grosze']) }}</span>
                <span class="st-kpi-sub">Wycena po ostatniej cenie zakupu</span>
            </div>
            <div class="st-kpi">
                <span class="st-kpi-label">Wartość różnic netto</span>
                <span class="st-kpi-val">{{ \App\Filament\Shop\Support::money($totals['diff_value_net_grosze']) }}</span>
                <span class="st-kpi-sub">
                    Otworzył: {{ $stocktake->opener->name ?? 'brak danych' }}
                    @if ($stocktake->closer !== null)
                        · Zamknął: {{ $stocktake->closer->name }}
                    @endif
                </span>
            </div>
        </section>

        @if ($stocktake->isOpen() && $canWrite)
            <section
                class="st-card"
                aria-labelledby="stocktake-scanner-heading"
                data-barcode-scanner
                wire:ignore.self
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="stocktake-scanner-heading" class="text-base font-semibold">Skanuj lub wyszukaj pozycję</h2>
                    <span class="st-meta">Czytnik USB działa jak klawiatura, Enter dodaje +1 do licznika</span>
                </div>

                <form wire:submit="submitScan" class="st-row" data-barcode-form>
                    <div class="st-field">
                        <label for="stocktake-scan-input">Kod lub nazwa</label>
                        <input
                            id="stocktake-scan-input"
                            type="text"
                            wire:model="scanInput"
                            class="st-input"
                            placeholder="Zeskanuj EAN / kod 29… albo wpisz nazwę i naciśnij Enter"
                            autocomplete="off"
                            autofocus
                            data-barcode-input
                        >
                    </div>
                    <button type="submit" class="st-btn">Dodaj +1</button>
                    <button
                        type="button"
                        class="st-btn st-btn-secondary"
                        hidden
                        aria-expanded="false"
                        aria-controls="stocktake-camera-panel"
                        data-barcode-trigger
                    >
                        Skanuj aparatem
                    </button>
                </form>

                <div
                    id="stocktake-camera-panel"
                    class="st-camera-panel"
                    hidden
                    wire:ignore
                    data-barcode-panel
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <strong>Podgląd aparatu: skieruj na kod kreskowy</strong>
                        <button type="button" class="st-btn st-btn-secondary" data-barcode-close>Zamknij aparat</button>
                    </div>
                    <video class="st-camera-video" playsinline muted data-barcode-video></video>
                </div>

                <div role="status" aria-live="polite" aria-atomic="true" class="sr-only" data-barcode-live></div>

                <div aria-live="polite" aria-atomic="true">
                    @if ($scanError !== null)
                        <div class="st-alert st-alert--error" role="alert">{{ $scanError }}</div>
                    @endif

                    @if ($scanMessage !== null)
                        <div class="st-alert st-alert--info" role="status">{{ $scanMessage }}</div>
                    @endif

                    @if ($scanMatches !== [])
                        <div class="st-alert st-alert--warn mt-2">
                            <p class="font-semibold mb-2">Wybierz pozycję do naliczenia (+1):</p>
                            <div class="st-tiles">
                                @foreach ($scanMatches as $match)
                                    <button
                                        type="button"
                                        class="st-tile"
                                        wire:click="incrementItem({{ $match['stock_item_id'] }})"
                                    >
                                        <span class="font-semibold">
                                            {{ $match['name'] }}
                                            @if ($match['variant'] !== '')
                                                ({{ $match['variant'] }})
                                            @endif
                                        </span>
                                        <span class="st-meta">
                                            {{ $match['internal_ean13'] ?: ($match['ean'] ?: 'Bez EAN') }}
                                            · księgowo: {{ $match['expected_qty'] }}
                                            · policzono: {{ $match['counted_qty'] !== null ? $match['counted_qty'] : 'brak danych' }} {{ $match['unit_label'] }}
                                        </span>
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        <section class="st-card" aria-labelledby="stocktake-lines-heading">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="stocktake-lines-heading" class="text-base font-semibold">Pozycje spisu ({{ count($rows) }} widocznych)</h2>
                <div class="st-row">
                    <div class="st-field" style="flex: 1 1 14rem;">
                        <label for="stocktake-list-filter" class="sr-only">Filtruj listę pozycji</label>
                        <input
                            id="stocktake-list-filter"
                            type="search"
                            wire:model.live.debounce.200ms="listFilter"
                            class="st-input"
                            placeholder="Filtruj listę po nazwie, EAN lub uwadze…"
                        >
                    </div>
                    <label class="st-checkbox-label">
                        <input type="checkbox" wire:model.live="onlyUncounted">
                        <span>Niepoliczone ({{ $totals['uncounted_items_count'] }})</span>
                    </label>
                    <label class="st-checkbox-label">
                        <input type="checkbox" wire:model.live="onlyDifferences">
                        <span>Z różnicą ({{ $totals['diff_items_count'] }})</span>
                    </label>
                </div>
            </div>

            <div class="st-table-wrap">
                <table class="st-table">
                    <thead>
                        <tr>
                            <th scope="col">Pozycja</th>
                            <th scope="col" class="num">Księgowa</th>
                            <th scope="col">Policzona</th>
                            <th scope="col" class="num">Różnica</th>
                            <th scope="col" class="num">Zakup netto</th>
                            <th scope="col" class="num">Wartość netto</th>
                            <th scope="col">Uwaga</th>
                            @if ($stocktake->isOpen() && $canWrite)
                                <th scope="col">Zapis</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            @php
                                $line = $row['line'];
                                $item = $line->stockItem;
                                $itemId = $item->id;
                                $diff = $row['diff_qty'];
                                $touched = $lastTouchedStockItemId === $itemId;
                            @endphp
                            <tr wire:key="st-line-{{ $line->id }}" @class(['st-row-touched' => $touched])>
                                <td>
                                    <strong>{{ $item->name }}</strong>
                                    @if ($item->variant !== '')
                                        <span class="st-meta">({{ $item->variant }})</span>
                                    @endif
                                    <div class="st-meta">
                                        {{ $item->internal_ean13 ?: 'brak danych' }}
                                        @if ($item->ean !== null)
                                            · EAN {{ $item->ean }}
                                        @endif
                                        · {{ $item->unit->label() }}
                                    </div>
                                </td>
                                <td class="num">
                                    <div>{{ $row['expected_after_movements'] }}</div>
                                    @if ($row['movements_qty'] !== 0)
                                        <div class="st-meta">
                                            otw. {{ $row['expected_qty'] }}, ruchy {{ sprintf('%+d', $row['movements_qty']) }}
                                        </div>
                                    @endif
                                </td>
                                <td>
                                    @if ($stocktake->isOpen() && $canWrite)
                                        <div class="st-qty-group">
                                            <button
                                                type="button"
                                                class="st-btn st-btn-step"
                                                wire:click="decrementItem({{ $itemId }})"
                                                aria-label="Zmniejsz policzoną ilość dla {{ $item->name }}"
                                            >−</button>
                                            <label class="sr-only" for="st-qty-{{ $itemId }}">Ilość policzona dla {{ $item->name }}</label>
                                            <input
                                                id="st-qty-{{ $itemId }}"
                                                type="number"
                                                min="0"
                                                step="1"
                                                wire:model="countedInputs.{{ $itemId }}"
                                                wire:keydown.enter.prevent="saveLine({{ $itemId }})"
                                                class="st-qty-input"
                                                placeholder="brak"
                                            >
                                            <button
                                                type="button"
                                                class="st-btn st-btn-step"
                                                wire:click="incrementItem({{ $itemId }})"
                                                aria-label="Zwiększ policzoną ilość dla {{ $item->name }}"
                                            >+</button>
                                        </div>
                                    @else
                                        <span>{{ $row['counted_qty'] !== null ? $row['counted_qty'] : 'brak danych' }}</span>
                                    @endif
                                </td>
                                <td class="num @if ($diff !== null && $diff < 0) st-diff-neg @elseif ($diff !== null && $diff > 0) st-diff-pos @endif">
                                    @if ($diff === null)
                                        brak danych
                                    @elseif ($diff === 0)
                                        0
                                    @else
                                        {{ sprintf('%+d', $diff) }}
                                    @endif
                                </td>
                                <td class="num">{{ \App\Filament\Shop\Support::money($row['unit_cost_net_grosze']) }}</td>
                                <td class="num">{{ \App\Filament\Shop\Support::money($row['valuation_net_grosze']) }}</td>
                                <td>
                                    @if ($stocktake->isOpen() && $canWrite)
                                        <label class="sr-only" for="st-note-{{ $itemId }}">Uwaga dla {{ $item->name }}</label>
                                        <input
                                            id="st-note-{{ $itemId }}"
                                            type="text"
                                            maxlength="255"
                                            wire:model="noteInputs.{{ $itemId }}"
                                            wire:keydown.enter.prevent="saveLine({{ $itemId }})"
                                            class="st-note-input"
                                            placeholder="Uwaga…"
                                        >
                                    @else
                                        <span>{{ $line->note ?: 'brak danych' }}</span>
                                    @endif
                                </td>
                                @if ($stocktake->isOpen() && $canWrite)
                                    <td>
                                        <button
                                            type="button"
                                            class="st-btn st-btn-secondary"
                                            wire:click="saveLine({{ $itemId }})"
                                            aria-label="Zapisz ilość i uwagę dla {{ $item->name }}"
                                        >
                                            Zapisz
                                        </button>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $stocktake->isOpen() && $canWrite ? 8 : 7 }}" class="st-meta">
                                    Brak pozycji spełniających wybrane filtry.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-filament-panels::page>
