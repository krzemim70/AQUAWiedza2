@push('styles')
    <style>
        .pos-wrap {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.25rem;
            min-width: 0;
        }
        .pos-grid {
            display: grid;
            gap: 1.25rem;
            grid-template-columns: minmax(0, 1fr);
            min-width: 0;
        }
        @media (min-width: 1024px) {
            .pos-grid {
                grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
                align-items: start;
            }
        }
        .pos-card {
            background: #fff;
            border: 1px solid var(--color-line, #e3e9e7);
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem;
        }
        .pos-row {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
            align-items: flex-end;
        }
        .pos-field {
            display: grid;
            flex: 1 1 12rem;
            gap: .35rem;
            min-width: 0;
        }
        .pos-field label {
            font-size: .875rem;
            font-weight: 600;
        }
        .pos-input, .pos-select {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            width: 100%;
        }
        .pos-btn {
            align-items: center;
            background: #14201f;
            border: 1px solid transparent;
            border-radius: 999px;
            color: #fff;
            cursor: pointer;
            display: inline-flex;
            font-weight: 600;
            gap: .4rem;
            justify-content: center;
            min-height: 2.75rem;
            min-width: 2.75rem;
            padding: .5rem 1.15rem;
            text-decoration: none;
        }
        .pos-btn-secondary {
            background: #fff;
            border-color: #566360;
            color: #14201f;
        }
        .pos-btn-danger {
            background: #fff;
            border-color: #943432;
            color: #943432;
        }
        .pos-btn:disabled {
            cursor: not-allowed;
            opacity: .5;
        }
        .pos-tiles {
            display: grid;
            gap: .65rem;
            grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr));
        }
        .pos-tile {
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
        .pos-tile:hover {
            border-color: #176b68;
        }
        .pos-tile-title {
            font-weight: 600;
            line-height: 1.25;
            overflow-wrap: anywhere;
        }
        .pos-tile-meta {
            color: #566360;
            font-size: .8rem;
        }
        .pos-alert {
            border: 1px solid #cfd8d5;
            border-radius: .75rem;
            padding: .85rem 1rem;
        }
        .pos-alert--error {
            background: #fef2f2;
            border-color: #943432;
            color: #943432;
        }
        .pos-alert--info {
            background: #f3f8f6;
            border-color: #176b68;
        }
        .pos-alert--warn {
            background: #fffbeb;
            border-color: #b45309;
        }
        .pos-table-wrap {
            overflow-x: auto;
        }
        .pos-table {
            border-collapse: collapse;
            width: 100%;
        }
        .pos-table th, .pos-table td {
            border-bottom: 1px solid #e3e9e7;
            padding: .6rem .45rem;
            text-align: left;
            vertical-align: middle;
        }
        .pos-table th.num, .pos-table td.num {
            text-align: right;
            white-space: nowrap;
        }
        .pos-qty-box {
            align-items: center;
            display: inline-flex;
            gap: .35rem;
        }
        .pos-price-input {
            border: 1px solid #cfd8d5;
            border-radius: .5rem;
            min-height: 2.75rem;
            padding: .35rem .5rem;
            text-align: right;
            width: 5.5rem;
        }
        .pos-wrap :focus-visible {
            outline: 3px solid #2f8f88;
            outline-offset: 2px;
        }
        .pos-camera-panel {
            background: #0b2523;
            border-radius: .85rem;
            color: #fff;
            display: grid;
            gap: .75rem;
            padding: 1rem;
        }
        .pos-camera-video {
            aspect-ratio: 16 / 9;
            background: #000;
            border-radius: .65rem;
            max-height: 20rem;
            object-fit: cover;
            width: 100%;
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
    <div class="pos-wrap">
        @if (! $canWrite && $writeDecision !== null)
            <div class="pos-alert pos-alert--warn" role="status" aria-live="polite">
                <strong>Tryb tylko do odczytu:</strong> {{ $writeDecision->message }}
                @if ($writeDecision->reason === 'dpa_required')
                    <a class="underline font-semibold" href="{{ $dpaUrl }}">Przejdź do umowy powierzenia RODO</a>
                @endif
            </div>
        @endif

        @if ($lastSaleNo !== null)
            <div class="pos-alert pos-alert--info" role="status" aria-live="polite">
                <strong>Zarejestrowano sprzedaż {{ $lastSaleNo }}.</strong>
                @if ($lastSaleUrl !== null)
                    <a class="underline font-semibold" href="{{ $lastSaleUrl }}">Zobacz szczegóły i podsumowanie PTU</a>
                @endif
            </div>
        @endif

        <div class="pos-grid">
            <div class="grid gap-5 min-w-0">
                <section class="pos-card" aria-labelledby="scanner-heading" data-barcode-scanner wire:ignore.self>
                    <h2 id="scanner-heading" class="text-base font-semibold">Skaner kodów kreskowych i placówka</h2>

                    <div class="pos-row">
                        <div class="pos-field">
                            <label for="pos-location">Placówka sprzedaży</label>
                            <select id="pos-location" wire:model.live="locationId" class="pos-select">
                                @foreach ($locations as $loc)
                                    <option value="{{ $loc->id }}">{{ $loc->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <form wire:submit="scanBarcode" class="pos-row" data-barcode-form>
                        <div class="pos-field">
                            <label for="pos-barcode">Zeskanuj lub wpisz kod EAN (towar `29…`, fabryczny EAN albo zamówienie `20..28`)</label>
                            <input
                                id="pos-barcode"
                                type="text"
                                wire:model="barcodeInput"
                                class="pos-input"
                                placeholder="Np. 2900000000012 lub 5901234567893"
                                autocomplete="off"
                                data-barcode-input
                            >
                        </div>
                        <button type="submit" class="pos-btn">Zastosuj kod</button>
                        <button
                            type="button"
                            class="pos-btn pos-btn-secondary"
                            hidden
                            wire:ignore
                            aria-expanded="false"
                            aria-controls="pos-camera-panel"
                            data-barcode-trigger
                        >
                            Skanuj aparatem
                        </button>
                    </form>

                    <div
                        id="pos-camera-panel"
                        class="pos-camera-panel"
                        hidden
                        wire:ignore
                        data-barcode-panel
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <strong>Podgląd aparatu — skieruj na kod kreskowy</strong>
                            <button type="button" class="pos-btn pos-btn-secondary" data-barcode-close>Zamknij aparat</button>
                        </div>
                        <video class="pos-camera-video" playsinline muted data-barcode-video></video>
                    </div>

                    <div role="status" aria-live="polite" aria-atomic="true" class="sr-only" data-barcode-live></div>

                    <div aria-live="polite" aria-atomic="true">
                        @if ($scanError !== null)
                            <div class="pos-alert pos-alert--error" role="alert">{{ $scanError }}</div>
                        @endif

                        @if ($scannedOrder !== null)
                            <div class="pos-alert pos-alert--info">
                                <p>
                                    <strong>Rozpoznano zamówienie Aikwarium #{{ $scannedOrder['id'] }}</strong>
                                    ({{ $scannedOrder['state_label'] }} · {{ \App\Filament\Shop\Support::money($scannedOrder['total_grosze']) }})
                                </p>
                                @if ($scannedOrder['location_mismatch'])
                                    <p class="mt-1 text-sm">Uwaga: zamówienie jest przypisane do innej placówki niż wybrana.</p>
                                @endif
                                <div class="mt-3">
                                    <a href="{{ $scannedOrder['view_url'] }}" class="pos-btn">Otwórz zamówienie #{{ $scannedOrder['id'] }}</a>
                                </div>
                            </div>
                        @endif

                        @if ($ambiguousMatches !== [])
                            <div class="pos-alert pos-alert--warn">
                                <p class="font-semibold mb-2">Kod EAN pasuje do kilku wariantów — wybierz pozycję:</p>
                                <div class="pos-tiles">
                                    @foreach ($ambiguousMatches as $match)
                                        <button type="button" class="pos-tile" wire:click="addItemById({{ $match['id'] }})">
                                            <span class="pos-tile-title">{{ $match['name'] }} @if ($match['variant'] !== '') ({{ $match['variant'] }}) @endif</span>
                                            <span class="pos-tile-meta">{{ \App\Filament\Shop\Support::money($match['price_grosze']) }} · stan: {{ $match['sellable_qty'] }}</span>
                                        </button>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </section>

                <section class="pos-card" aria-labelledby="search-heading">
                    <h2 id="search-heading" class="text-base font-semibold">Wyszukiwarka kartoteki i szybkie kafelki</h2>

                    <div class="pos-field">
                        <label for="pos-search">Szukaj po nazwie, wariancie, SKU lub kodzie EAN</label>
                        <input
                            id="pos-search"
                            type="search"
                            wire:model.live.debounce.250ms="searchQuery"
                            class="pos-input"
                            placeholder="Wpisz min. 2 znaki…"
                        >
                    </div>

                    @if ($searchHits->isNotEmpty())
                        <div class="pos-tiles" aria-label="Wyniki wyszukiwania kartoteki">
                            @foreach ($searchHits as $hit)
                                <button type="button" class="pos-tile" wire:click="addItemById({{ $hit->id }})">
                                    <span class="pos-tile-title">{{ $hit->name }} @if ($hit->variant !== '') ({{ $hit->variant }}) @endif</span>
                                    <span class="pos-tile-meta">{{ \App\Filament\Shop\Support::money($hit->retail_price_grosze) }} · {{ $hit->sellable_qty }} {{ $hit->unit->label() }} · VAT {{ $hit->vat_rate->label() }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div>
                        <p class="pos-tile-meta mb-2">Szybki wybór — fauna, flora i pozycje bez kodu producenta:</p>
                        @if ($quickTiles->isEmpty())
                            <p class="pos-tile-meta">Brak dostępnych pozycji do szybkiego wyboru w tej placówce.</p>
                        @else
                            <div class="pos-tiles">
                                @foreach ($quickTiles as $tile)
                                    <button type="button" class="pos-tile" wire:click="addItemById({{ $tile->id }})">
                                        <span class="pos-tile-title">{{ $tile->name }} @if ($tile->variant !== '') ({{ $tile->variant }}) @endif</span>
                                        <span class="pos-tile-meta">{{ \App\Filament\Shop\Support::money($tile->retail_price_grosze) }} · {{ $tile->sellable_qty }} {{ $tile->unit->label() }} · VAT {{ $tile->vat_rate->label() }}</span>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </section>

                <section class="pos-card" aria-labelledby="cart-heading">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="cart-heading" class="text-base font-semibold">Koszyk sprzedaży z lady</h2>
                        @if ($cart !== [])
                            <button type="button" class="pos-btn pos-btn-secondary" wire:click="clearCart">Wyczyść koszyk</button>
                        @endif
                    </div>

                    @if ($cart === [])
                        <p class="pos-tile-meta">Koszyk jest pusty. Zeskanuj kod kreskowy lub wybierz pozycję z listy.</p>
                    @else
                        <div class="pos-table-wrap">
                            <table class="pos-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Pozycja</th>
                                        <th scope="col">PTU</th>
                                        <th scope="col">Ilość</th>
                                        <th scope="col" class="num">Cena brutto (zł)</th>
                                        <th scope="col">Usuń</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($cart as $itemId => $row)
                                        <tr wire:key="pos-row-{{ $itemId }}">
                                            <td>
                                                <strong>{{ $row['name'] }}</strong>
                                                @if ($row['variant'] !== '')
                                                    <div class="pos-tile-meta">{{ $row['variant'] }}</div>
                                                @endif
                                                <div class="pos-tile-meta">Dostępne: {{ $row['max_qty'] }} {{ $row['unit_label'] }}</div>
                                            </td>
                                            <td>{{ $row['vat_label'] }}</td>
                                            <td>
                                                <div class="pos-qty-box">
                                                    <button type="button" class="pos-btn pos-btn-secondary" wire:click="decrementQty({{ $itemId }})" aria-label="Zmniejsz ilość {{ $row['name'] }}">−</button>
                                                    <span aria-label="Ilość">{{ $row['qty'] }}</span>
                                                    <button type="button" class="pos-btn pos-btn-secondary" wire:click="incrementQty({{ $itemId }})" aria-label="Zwiększ ilość {{ $row['name'] }}">+</button>
                                                </div>
                                            </td>
                                            <td class="num">
                                                <label class="sr-only" for="price-{{ $itemId }}">Cena brutto dla {{ $row['name'] }}</label>
                                                <input
                                                    id="price-{{ $itemId }}"
                                                    type="text"
                                                    wire:model.live.debounce.250ms="cart.{{ $itemId }}.price_zl"
                                                    class="pos-price-input"
                                                >
                                            </td>
                                            <td>
                                                <button type="button" class="pos-btn pos-btn-danger" wire:click="removeFromCart({{ $itemId }})" aria-label="Usuń {{ $row['name'] }}">Usuń</button>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>
            </div>

            <aside class="pos-card" aria-labelledby="ptu-heading">
                <h2 id="ptu-heading" class="text-base font-semibold">Podsumowanie stawek PTU na kasę fiskalną</h2>
                <p class="pos-tile-meta">
                    Zestawienie operacyjne — nie stanowi kasy fiskalnej. Wbij poniższe kwoty według stawek PTU na fizycznej kasie fiskalnej sklepu.
                </p>

                <div class="pos-table-wrap" aria-live="polite" aria-atomic="true">
                    <table class="pos-table">
                        <thead>
                            <tr>
                                <th scope="col">Stawka</th>
                                <th scope="col" class="num">Netto</th>
                                <th scope="col" class="num">VAT</th>
                                <th scope="col" class="num">Brutto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($ptuSummary as $ptu)
                                <tr>
                                    <th scope="row">{{ $ptu['label'] }}</th>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($ptu['net_grosze']) }}</td>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($ptu['vat_grosze']) }}</td>
                                    <td class="num"><strong>{{ \App\Filament\Shop\Support::money($ptu['gross_grosze']) }}</strong></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="pos-tile-meta">Brak pozycji w koszyku.</td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr>
                                <th scope="row" colspan="3">Razem do zapłaty brutto</th>
                                <td class="num"><strong>{{ \App\Filament\Shop\Support::money($totalGross) }}</strong></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div class="pos-field">
                    <label for="pos-payment">Forma płatności</label>
                    <select id="pos-payment" wire:model="paymentMethod" class="pos-select">
                        @foreach ($paymentMethods as $method)
                            <option value="{{ $method->value }}">{{ $method->label() }}</option>
                        @endforeach
                    </select>
                </div>

                @if ($submitError !== null)
                    <div class="pos-alert pos-alert--error" role="alert">{{ $submitError }}</div>
                @endif

                <button
                    type="button"
                    class="pos-btn"
                    wire:click="submitSale"
                    @disabled(! $canWrite || $cart === [])
                >
                    Wydaj ze stanu
                </button>
            </aside>
        </div>
    </div>
</x-filament-panels::page>
