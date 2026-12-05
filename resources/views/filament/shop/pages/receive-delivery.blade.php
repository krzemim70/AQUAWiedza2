@push('styles')
    <style>
        .dlv-wrap {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.25rem;
            min-width: 0;
        }
        .dlv-card {
            background: #fff;
            border: 1px solid var(--color-line, #e3e9e7);
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem;
        }
        .dlv-grid-meta {
            display: grid;
            gap: .85rem;
            grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr));
        }
        .dlv-row {
            align-items: flex-end;
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
        }
        .dlv-field {
            display: grid;
            flex: 1 1 13rem;
            gap: .35rem;
            min-width: 0;
        }
        .dlv-field label {
            font-size: .875rem;
            font-weight: 600;
        }
        .dlv-input, .dlv-select {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            width: 100%;
        }
        .dlv-input-sm {
            min-height: 2.75rem;
            padding: .4rem .55rem;
            width: 5.75rem;
        }
        .dlv-btn {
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
            padding: .5rem 1.15rem;
            text-decoration: none;
        }
        .dlv-btn-secondary {
            background: #fff;
            border-color: #566360;
            color: #14201f;
        }
        .dlv-btn-danger {
            background: #fff;
            border-color: #943432;
            color: #943432;
        }
        .dlv-btn:disabled {
            cursor: not-allowed;
            opacity: .5;
        }
        .dlv-alert {
            border: 1px solid #cfd8d5;
            border-radius: .75rem;
            padding: .85rem 1rem;
        }
        .dlv-alert--info {
            background: #f3f8f6;
            border-color: #176b68;
        }
        .dlv-alert--warn {
            background: #fffbeb;
            border-color: #b45309;
        }
        .dlv-alert--error {
            background: #fef2f2;
            border-color: #943432;
            color: #943432;
        }
        .dlv-camera-panel {
            background: #0b2523;
            border-radius: .85rem;
            color: #fff;
            display: grid;
            gap: .75rem;
            padding: 1rem;
        }
        .dlv-camera-video {
            aspect-ratio: 16 / 9;
            background: #000;
            border-radius: .65rem;
            max-height: 20rem;
            object-fit: cover;
            width: 100%;
        }
        .dlv-tiles {
            display: grid;
            gap: .65rem;
            grid-template-columns: repeat(auto-fill, minmax(12rem, 1fr));
        }
        .dlv-tile {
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
        .dlv-meta {
            color: #566360;
            font-size: .8rem;
        }
        .dlv-table-wrap {
            overflow-x: auto;
        }
        .dlv-table {
            border-collapse: collapse;
            width: 100%;
        }
        .dlv-table th, .dlv-table td {
            border-bottom: 1px solid #e3e9e7;
            font-size: .875rem;
            padding: .6rem .45rem;
            text-align: left;
            vertical-align: top;
        }
        .dlv-check {
            align-items: center;
            cursor: pointer;
            display: inline-flex;
            gap: .45rem;
            min-height: 2.75rem;
        }
        .dlv-check input {
            height: 1.15rem;
            width: 1.15rem;
        }
        .dlv-wrap :focus-visible {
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
    <div class="dlv-wrap">
        <div class="dlv-row">
            <a href="{{ $deliveriesUrl }}" class="dlv-btn dlv-btn-secondary">Wróć do listy dostaw (PZ)</a>
        </div>

        <section class="dlv-card" aria-labelledby="dlv-header-heading">
            <h2 id="dlv-header-heading" class="text-base font-semibold">1. Nagłówek dostawy (PZ)</h2>

            <div class="dlv-grid-meta">
                <div class="dlv-field">
                    <label for="dlv-location">Placówka</label>
                    <select id="dlv-location" wire:model.live="locationId" class="dlv-select">
                        @foreach ($locations as $loc)
                            <option value="{{ $loc->id }}">{{ $loc->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="dlv-field">
                    <label for="dlv-supplier">Dostawca (opcjonalnie)</label>
                    <select id="dlv-supplier" wire:model="supplierId" class="dlv-select">
                        <option value="">— Bez dostawcy —</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="dlv-field">
                    <label for="dlv-doc-number">Numer dokumentu / faktury</label>
                    <input id="dlv-doc-number" type="text" wire:model="docNumber" maxlength="80" class="dlv-input" placeholder="Np. FV/2026/12/01" required>
                </div>
                <div class="dlv-field">
                    <label for="dlv-issued-on">Data wystawienia</label>
                    <input id="dlv-issued-on" type="date" wire:model="issuedOn" class="dlv-input" required>
                </div>
                <div class="dlv-field">
                    <label for="dlv-due-on">Termin płatności (opcjonalnie)</label>
                    <input id="dlv-due-on" type="date" wire:model="dueOn" class="dlv-input">
                </div>
                <div class="dlv-field">
                    <label for="dlv-ksef-ref">Numer KSeF (opcjonalnie)</label>
                    <input id="dlv-ksef-ref" type="text" wire:model="ksefRef" maxlength="80" class="dlv-input">
                </div>
            </div>

            <div class="dlv-field">
                <label for="dlv-note">Uwagi (opcjonalnie)</label>
                <input id="dlv-note" type="text" wire:model="note" maxlength="255" class="dlv-input">
            </div>
        </section>

        <section class="dlv-card" aria-labelledby="dlv-scanner-heading" data-barcode-scanner wire:ignore.self>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="dlv-scanner-heading" class="text-base font-semibold">2. Skanuj kod kreskowy lub wybierz pozycję</h2>
                <span class="dlv-meta">Czytnik USB lub aparat telefonu — kolejny skan tej samej pozycji zwiększa ilość +1</span>
            </div>

            <form wire:submit="scanBarcode" class="dlv-row" data-barcode-form>
                <div class="dlv-field">
                    <label for="delivery-barcode">Kod EAN producenta lub etykieta 29…</label>
                    <input
                        id="delivery-barcode"
                        type="text"
                        wire:model="barcodeInput"
                        class="dlv-input"
                        placeholder="Zeskanuj kod kreskowy i naciśnij Enter"
                        autocomplete="off"
                        data-barcode-input
                    >
                </div>
                <button type="submit" class="dlv-btn">Dodaj po kodzie</button>
                <button
                    type="button"
                    class="dlv-btn dlv-btn-secondary"
                    hidden
                    wire:ignore
                    aria-expanded="false"
                    aria-controls="delivery-camera-panel"
                    data-barcode-trigger
                >
                    Skanuj aparatem
                </button>
            </form>

            <div
                id="delivery-camera-panel"
                class="dlv-camera-panel"
                hidden
                wire:ignore
                data-barcode-panel
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <strong>Podgląd aparatu — skieruj na kod kreskowy</strong>
                    <button type="button" class="dlv-btn dlv-btn-secondary" data-barcode-close>Zamknij aparat</button>
                </div>
                <video class="dlv-camera-video" playsinline muted data-barcode-video></video>
            </div>

            <div role="status" aria-live="polite" aria-atomic="true" class="sr-only" data-barcode-live></div>

            <div class="dlv-row">
                <div class="dlv-field">
                    <label for="dlv-manual-select">Lub wybierz ręcznie z kartoteki placówki</label>
                    <select id="dlv-manual-select" wire:model="selectedStockItemId" class="dlv-select">
                        <option value="">— Wybierz pozycję —</option>
                        @foreach ($stockItems as $item)
                            <option value="{{ $item->id }}">
                                {{ $item->name }}@if ($item->variant !== '') ({{ $item->variant }})@endif
                                @if ($item->ean !== null) · EAN {{ $item->ean }}@endif
                            </option>
                        @endforeach
                    </select>
                </div>
                <button type="button" class="dlv-btn dlv-btn-secondary" wire:click="addSelectedItem">Dodaj pozycję</button>
            </div>

            <div aria-live="polite" aria-atomic="true">
                @if ($scanError !== null)
                    <div class="dlv-alert dlv-alert--error" role="alert">{{ $scanError }}</div>
                @endif
                @if ($scanMessage !== null)
                    <div class="dlv-alert dlv-alert--info" role="status">{{ $scanMessage }}</div>
                @endif
                @if ($ambiguousMatches !== [])
                    <div class="dlv-alert dlv-alert--warn mt-2">
                        <p class="font-semibold mb-2">Kod EAN pasuje do kilku wariantów — wybierz właściwy:</p>
                        <div class="dlv-tiles">
                            @foreach ($ambiguousMatches as $match)
                                <button type="button" class="dlv-tile" wire:click="addStockItem({{ $match['id'] }})">
                                    <span class="font-semibold">{{ $match['name'] }} @if ($match['variant'] !== '') ({{ $match['variant'] }}) @endif</span>
                                    <span class="dlv-meta">{{ $match['internal_ean13'] ?: ($match['ean'] ?: 'Bez EAN') }} · stan: {{ $match['sellable_qty'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </section>

        <section class="dlv-card" aria-labelledby="dlv-lines-heading">
            <h2 id="dlv-lines-heading" class="text-base font-semibold">3. Pozycje dostawy ({{ count($lines) }})</h2>

            @if ($lines === [])
                <p class="dlv-meta">Brak dodanych pozycji. Zeskanuj kod kreskowy produktu lub wybierz pozycję z kartoteki.</p>
            @else
                <div class="dlv-table-wrap">
                    <table class="dlv-table">
                        <thead>
                            <tr>
                                <th scope="col">Pozycja</th>
                                <th scope="col">Ilość</th>
                                <th scope="col">Zakup netto (zł)</th>
                                <th scope="col">VAT</th>
                                <th scope="col">Nowa cena det. (zł)</th>
                                <th scope="col">Ważność / partia</th>
                                <th scope="col">Kwarantanna</th>
                                <th scope="col">Usuń</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $itemId => $row)
                                <tr wire:key="dlv-line-{{ $itemId }}">
                                    <td>
                                        <strong>{{ $row['name'] }}</strong>
                                        @if ($row['variant'] !== '')
                                            <div class="dlv-meta">{{ $row['variant'] }}</div>
                                        @endif
                                        <div class="dlv-meta">{{ $row['unit_label'] }}</div>
                                    </td>
                                    <td>
                                        <label class="sr-only" for="dlv-qty-{{ $itemId }}">Ilość dla {{ $row['name'] }}</label>
                                        <input id="dlv-qty-{{ $itemId }}" type="number" min="1" step="1" wire:model="lines.{{ $itemId }}.qty" class="dlv-input dlv-input-sm">
                                    </td>
                                    <td>
                                        <label class="sr-only" for="dlv-cost-{{ $itemId }}">Cena zakupu netto dla {{ $row['name'] }}</label>
                                        <input id="dlv-cost-{{ $itemId }}" type="text" wire:model="lines.{{ $itemId }}.unit_cost_net_zl" class="dlv-input dlv-input-sm">
                                    </td>
                                    <td>
                                        <label class="sr-only" for="dlv-vat-{{ $itemId }}">VAT dla {{ $row['name'] }}</label>
                                        <select id="dlv-vat-{{ $itemId }}" wire:model="lines.{{ $itemId }}.vat_rate" class="dlv-select" style="width: 5.5rem;">
                                            @foreach ($vatRates as $rate)
                                                <option value="{{ $rate->value }}">{{ $rate->label() }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td>
                                        <label class="sr-only" for="dlv-retail-{{ $itemId }}">Nowa cena detaliczna dla {{ $row['name'] }}</label>
                                        <input id="dlv-retail-{{ $itemId }}" type="text" wire:model="lines.{{ $itemId }}.retail_price_zl" class="dlv-input dlv-input-sm" placeholder="opcjonalnie">
                                    </td>
                                    <td>
                                        <div class="grid gap-1">
                                            <label class="sr-only" for="dlv-exp-{{ $itemId }}">Data ważności dla {{ $row['name'] }}</label>
                                            <input id="dlv-exp-{{ $itemId }}" type="date" wire:model="lines.{{ $itemId }}.expires_at" class="dlv-input">
                                            <label class="sr-only" for="dlv-batch-{{ $itemId }}">Numer partii dla {{ $row['name'] }}</label>
                                            <input id="dlv-batch-{{ $itemId }}" type="text" maxlength="64" wire:model="lines.{{ $itemId }}.batch_code" class="dlv-input" placeholder="Nr partii">
                                        </div>
                                    </td>
                                    <td>
                                        <label class="dlv-check">
                                            <input type="checkbox" wire:model="lines.{{ $itemId }}.to_quarantine">
                                            <span class="dlv-meta">Tak</span>
                                        </label>
                                    </td>
                                    <td>
                                        <button type="button" class="dlv-btn dlv-btn-danger" wire:click="removeLine({{ $itemId }})" aria-label="Usuń {{ $row['name'] }}">Usuń</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div aria-live="polite" aria-atomic="true">
                @if ($submitError !== null)
                    <div class="dlv-alert dlv-alert--error" role="alert">{{ $submitError }}</div>
                @endif
            </div>

            <div class="dlv-row">
                <button type="button" class="dlv-btn" wire:click="submitDelivery" @disabled($lines === [])>
                    Zatwierdź i przyjmij dostawę PZ
                </button>
            </div>
        </section>
    </div>
</x-filament-panels::page>
