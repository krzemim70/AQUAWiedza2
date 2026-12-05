@push('styles')
    <style>
        .ksef-wrap {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.25rem;
            min-width: 0;
        }
        .ksef-card {
            background: #fff;
            border: 1px solid var(--color-line, #e3e9e7);
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem;
        }
        .ksef-row {
            display: flex;
            flex-wrap: wrap;
            gap: .85rem;
            align-items: flex-end;
        }
        .ksef-grid-meta {
            display: grid;
            gap: .85rem;
            grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr));
        }
        .ksef-field {
            display: grid;
            flex: 1 1 13rem;
            gap: .35rem;
            min-width: 0;
        }
        .ksef-field label {
            font-size: .875rem;
            font-weight: 600;
        }
        .ksef-input, .ksef-select {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            width: 100%;
        }
        .ksef-input-sm {
            min-height: 2.75rem;
            padding: .4rem .55rem;
            width: 6.5rem;
        }
        .ksef-btn {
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
            padding: .5rem 1.2rem;
            text-decoration: none;
        }
        .ksef-btn-secondary {
            background: #fff;
            border-color: #566360;
            color: #14201f;
        }
        .ksef-btn:disabled {
            cursor: not-allowed;
            opacity: .5;
        }
        .ksef-meta {
            color: #566360;
            font-size: .85rem;
        }
        .ksef-alert {
            border: 1px solid #cfd8d5;
            border-radius: .75rem;
            padding: .85rem 1rem;
        }
        .ksef-alert--error {
            background: #fef2f2;
            border-color: #943432;
            color: #943432;
        }
        .ksef-alert--info {
            background: #f3f8f6;
            border-color: #176b68;
            color: #14201f;
        }
        .ksef-alert--warn {
            background: #fffbeb;
            border-color: #b45309;
            color: #78350f;
        }
        .ksef-badge {
            border: 1px solid #cfd8d5;
            border-radius: 999px;
            display: inline-block;
            font-size: .75rem;
            font-weight: 600;
            padding: .15rem .6rem;
        }
        .ksef-badge--ok {
            background: #ecfdf5;
            border-color: #047857;
            color: #065f46;
        }
        .ksef-badge--info {
            background: #f3f8f6;
            border-color: #176b68;
            color: #115e59;
        }
        .ksef-badge--warn {
            background: #fffbeb;
            border-color: #b45309;
            color: #92400e;
        }
        .ksef-diff-up {
            color: #943432;
            font-weight: 600;
        }
        .ksef-diff-down {
            color: #065f46;
            font-weight: 600;
        }
        .ksef-table-wrap {
            overflow-x: auto;
        }
        .ksef-table {
            border-collapse: collapse;
            width: 100%;
        }
        .ksef-table th, .ksef-table td {
            border-bottom: 1px solid #e3e9e7;
            padding: .65rem .5rem;
            text-align: left;
            vertical-align: top;
        }
        .ksef-table th.num, .ksef-table td.num {
            text-align: right;
            white-space: nowrap;
        }
        .ksef-summary {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem 1.75rem;
        }
        .ksef-summary dt {
            color: #566360;
            font-size: .8rem;
        }
        .ksef-summary dd {
            font-size: 1.1rem;
            font-weight: 650;
        }
        .ksef-check {
            align-items: center;
            cursor: pointer;
            display: inline-flex;
            gap: .5rem;
            min-height: 2.75rem;
        }
        .ksef-check input {
            height: 1.15rem;
            width: 1.15rem;
        }
        .ksef-private-box {
            background: #f8faf9;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            display: grid;
            gap: .5rem;
            margin-top: .5rem;
            padding: .65rem;
        }
        .ksef-wrap :focus-visible {
            outline: 3px solid #2f8f88;
            outline-offset: 2px;
        }
    </style>
@endpush

<x-filament-panels::page>
    <div class="ksef-wrap">
        <div class="ksef-row">
            <a href="{{ $deliveriesUrl }}" class="ksef-btn ksef-btn-secondary">
                Wróć do listy dostaw (PZ)
            </a>
        </div>

        <section class="ksef-card" aria-labelledby="ksef-upload-heading">
            <h2 id="ksef-upload-heading" class="text-base font-semibold">1. Wczytaj plik XML faktury zakupowej KSeF (FA(3))</h2>
            <p id="ksef-upload-help" class="ksef-meta">
                Obsługiwane są faktury zakupowe ustrukturyzowane w formacie KSeF FA(3) w walucie PLN (pobrane z KSeF lub od hurtowni).
                Maksymalny rozmiar pliku: {{ number_format($maxBytes, 0, ',', ' ') }} bajtów. Faktury korygujące nie są obsługiwane.
            </p>

            <form wire:submit="parseXml" class="ksef-row">
                <div class="ksef-field">
                    <label for="ksef-location">Placówka przyjęcia dostawy</label>
                    <select id="ksef-location" wire:model.live="locationId" class="ksef-select">
                        @foreach ($locations as $loc)
                            <option value="{{ $loc->id }}">{{ $loc->name }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="ksef-field">
                    <label for="ksef-xml-file">Plik XML faktury FA(3)</label>
                    <input
                        id="ksef-xml-file"
                        type="file"
                        wire:model="xmlFile"
                        accept=".xml,application/xml,text/xml"
                        class="ksef-input"
                        aria-describedby="ksef-upload-help @if ($uploadError !== null) ksef-upload-error @endif"
                        @if ($uploadError !== null) aria-invalid="true" @endif
                    >
                </div>

                <button type="submit" class="ksef-btn" wire:loading.attr="disabled" wire:target="xmlFile,parseXml">
                    Wczytaj i przygotuj szkic
                </button>
            </form>

            <div aria-live="polite" aria-atomic="true">
                @if ($uploadError !== null)
                    <div id="ksef-upload-error" class="ksef-alert ksef-alert--error" role="alert">{{ $uploadError }}</div>
                @endif
            </div>
        </section>

        @if ($hasDraft)
            <section class="ksef-card" aria-labelledby="ksef-header-heading">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="ksef-header-heading" class="text-base font-semibold">2. Szkic dokumentu dostawy (PZ)</h2>
                    <button type="button" class="ksef-btn ksef-btn-secondary" wire:click="clearDraft">
                        Wyczyść i wgraj inny plik
                    </button>
                </div>

                <div class="ksef-alert {{ $supplierWillBeCreated ? 'ksef-alert--warn' : 'ksef-alert--info' }}" role="status">
                    <strong>Dostawca (sprzedawca z faktury):</strong> {{ $sellerName }} (NIP: {{ $sellerNip }})
                    @if ($supplierWillBeCreated)
                        — <span class="font-semibold">nowy dostawca, zostanie automatycznie utworzony przy zatwierdzeniu.</span>
                    @else
                        — <span class="font-semibold">dopasowano istniejącego dostawcę w kartotece sklepu.</span>
                    @endif
                </div>

                <div class="ksef-grid-meta">
                    <div class="ksef-field">
                        <label for="ksef-doc-number">Numer faktury</label>
                        <input id="ksef-doc-number" type="text" value="{{ $docNumber }}" class="ksef-input" readonly>
                    </div>
                    <div class="ksef-field">
                        <label for="ksef-issued-on">Data wystawienia</label>
                        <input id="ksef-issued-on" type="text" value="{{ $issuedOn }}" class="ksef-input" readonly>
                    </div>
                    <div class="ksef-field">
                        <label for="ksef-due-on">Termin płatności (RRRR-MM-DD)</label>
                        <input id="ksef-due-on" type="date" wire:model="dueOn" class="ksef-input">
                    </div>
                    <div class="ksef-field">
                        <label for="ksef-ref">Numer KSeF (opcjonalnie)</label>
                        <input id="ksef-ref" type="text" wire:model="ksefRef" maxlength="80" class="ksef-input" placeholder="Np. 5260250274-20261201-...">
                    </div>
                </div>

                <div class="ksef-row">
                    <div class="ksef-field">
                        <label for="ksef-note">Uwagi do dostawy PZ (opcjonalnie)</label>
                        <input id="ksef-note" type="text" wire:model="note" maxlength="255" class="ksef-input" placeholder="Np. uwagi do transportu lub rozbieżności">
                    </div>
                    <label class="ksef-check">
                        <input type="checkbox" wire:model="updateOfferPrices">
                        <span>Aktualizuj ceny regularne powiązanych ofert przy wpisaniu nowej ceny detalicznej</span>
                    </label>
                </div>

                <dl class="ksef-summary" aria-label="Podsumowanie szkicu dostawy">
                    <div>
                        <dt>Pozycje na fakturze</dt>
                        <dd>{{ count($lines) }}</dd>
                    </div>
                    <div>
                        <dt>Dopasowane do kartoteki</dt>
                        <dd>{{ $matchedCount }}</dd>
                    </div>
                    <div>
                        <dt>Nowe pozycje prywatne</dt>
                        <dd>{{ $privateCount }}</dd>
                    </div>
                    <div>
                        <dt>Wymagają dopasowania</dt>
                        <dd>{{ $unmatchedCount }}</dd>
                    </div>
                    <div>
                        <dt>Wartość netto</dt>
                        <dd>{{ \App\Filament\Shop\Support::money($totalNetGrosze) }}</dd>
                    </div>
                    <div>
                        <dt>Wartość brutto</dt>
                        <dd>{{ \App\Filament\Shop\Support::money($totalGrossGrosze) }}</dd>
                    </div>
                </dl>
            </section>

            <section class="ksef-card" aria-labelledby="ksef-lines-heading">
                <h2 id="ksef-lines-heading" class="text-base font-semibold">3. Dopasowanie pozycji i porównanie cen zakupu</h2>
                <p class="ksef-meta">
                    Dopasowanie automatyczne działa najpierw po kodzie EAN/GTIN, a następnie po zapamiętanym powiązaniu nazwy pozycji tego dostawcy.
                    Ręczne dopasowanie zostanie zapamiętane dla kolejnych faktur od tego dostawcy.
                </p>

                <div class="ksef-table-wrap" tabindex="0" role="region" aria-labelledby="ksef-lines-heading">
                    <table class="ksef-table">
                        <thead>
                            <tr>
                                <th scope="col">Lp.</th>
                                <th scope="col">Pozycja z faktury</th>
                                <th scope="col">Dopasowanie do kartoteki</th>
                                <th scope="col" class="num">Ilość</th>
                                <th scope="col" class="num">Zakup netto / VAT</th>
                                <th scope="col">Zmiana ceny zakupu</th>
                                <th scope="col">Przyjęcie (detal / ważność / kwar.)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $index => $row)
                                <tr wire:key="ksef-line-{{ $index }}">
                                    <th scope="row">{{ $row['line_number'] }}</th>
                                    <td>
                                        <strong>{{ $row['supplier_item_name'] }}</strong>
                                        <div class="ksef-meta">
                                            @if ($row['ean'] !== null)
                                                EAN/GTIN: {{ $row['ean'] }}
                                            @else
                                                Brak kodu EAN/GTIN
                                            @endif
                                            @if ($row['sku'] !== null)
                                                · Indeks: {{ $row['sku'] }}
                                            @endif
                                        </div>
                                        @if ($row['discount_grosze'] > 0)
                                            <div class="ksef-meta">
                                                Uwzględniono rabat na pozycji: −{{ \App\Filament\Shop\Support::money($row['discount_grosze']) }}
                                            </div>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="mb-2">
                                            @if ($row['match_source'] === 'ean')
                                                <span class="ksef-badge ksef-badge--ok">Dopasowano po EAN</span>
                                            @elseif ($row['match_source'] === 'mapping')
                                                <span class="ksef-badge ksef-badge--info">Zapamiętane powiązanie</span>
                                            @elseif ($row['match_source'] === 'manual')
                                                <span class="ksef-badge ksef-badge--info">Dopasowano ręcznie (zostanie zapamiętane)</span>
                                            @elseif ($row['match_source'] === 'create_private')
                                                <span class="ksef-badge ksef-badge--info">Nowa pozycja prywatna</span>
                                            @else
                                                <span class="ksef-badge ksef-badge--warn">Wymaga dopasowania</span>
                                            @endif
                                        </div>

                                        <label class="sr-only" for="line-target-{{ $index }}">
                                            Dopasowanie kartoteki dla pozycji {{ $row['supplier_item_name'] }}
                                        </label>
                                        <select
                                            id="line-target-{{ $index }}"
                                            wire:model.live="lines.{{ $index }}.target"
                                            class="ksef-select"
                                        >
                                            <option value="">— Wybierz pozycję z kartoteki —</option>
                                            <option value="{{ \App\Filament\Shop\Pages\ImportKsefDeliveryPage::TARGET_CREATE_PRIVATE }}">
                                                + Utwórz nową pozycję prywatną
                                            </option>
                                            @foreach ($stockItems as $item)
                                                <option value="{{ $item->id }}">
                                                    {{ $item->name }}@if ($item->variant !== '') ({{ $item->variant }})@endif
                                                    @if ($item->ean !== null) · EAN {{ $item->ean }}@endif
                                                </option>
                                            @endforeach
                                        </select>

                                        @if ($row['target'] === \App\Filament\Shop\Pages\ImportKsefDeliveryPage::TARGET_CREATE_PRIVATE)
                                            <div class="ksef-private-box">
                                                <div>
                                                    <label for="new-name-{{ $index }}" class="ksef-meta">Nazwa nowej pozycji prywatnej</label>
                                                    <input
                                                        id="new-name-{{ $index }}"
                                                        type="text"
                                                        wire:model="lines.{{ $index }}.new_item_name"
                                                        maxlength="255"
                                                        class="ksef-input"
                                                    >
                                                </div>
                                                <div class="ksef-row">
                                                    <div class="ksef-field">
                                                        <label for="new-unit-{{ $index }}" class="ksef-meta">Jednostka</label>
                                                        <select id="new-unit-{{ $index }}" wire:model="lines.{{ $index }}.new_item_unit" class="ksef-select">
                                                            @foreach ($units as $unit)
                                                                <option value="{{ $unit->value }}">{{ $unit->label() }}</option>
                                                            @endforeach
                                                        </select>
                                                    </div>
                                                    <div class="ksef-field">
                                                        <label for="new-ean-{{ $index }}" class="ksef-meta">EAN (opcjonalnie)</label>
                                                        <input
                                                            id="new-ean-{{ $index }}"
                                                            type="text"
                                                            wire:model="lines.{{ $index }}.new_item_ean"
                                                            maxlength="14"
                                                            class="ksef-input"
                                                        >
                                                    </div>
                                                </div>
                                            </div>
                                        @endif
                                    </td>
                                    <td class="num">
                                        <strong>{{ $row['qty'] }}</strong> {{ $row['raw_unit'] }}
                                    </td>
                                    <td class="num">
                                        <div><strong>{{ \App\Filament\Shop\Support::money($row['unit_cost_net_grosze']) }}</strong> netto</div>
                                        <div class="ksef-meta">
                                            {{ \App\Filament\Shop\Support::money($row['unit_cost_gross_grosze']) }} brutto · VAT {{ $row['vat_rate'] === 'zw' ? 'zw' : $row['vat_rate'].'%' }}
                                        </div>
                                    </td>
                                    <td>
                                        @if ($row['previous_cost_net_grosze'] !== null && $row['cost_diff_net_grosze'] !== null)
                                            <div class="ksef-meta">
                                                Poprzednio: {{ \App\Filament\Shop\Support::money($row['previous_cost_net_grosze']) }} netto
                                            </div>
                                            @if ($row['cost_diff_net_grosze'] > 0)
                                                <div class="ksef-diff-up">
                                                    ↑ +{{ \App\Filament\Shop\Support::money($row['cost_diff_net_grosze']) }}
                                                    @if ($row['cost_diff_percent'] !== null)
                                                        (+{{ number_format($row['cost_diff_percent'], 1, ',', ' ') }}%)
                                                    @endif
                                                </div>
                                            @elseif ($row['cost_diff_net_grosze'] < 0)
                                                <div class="ksef-diff-down">
                                                    ↓ −{{ \App\Filament\Shop\Support::money(abs($row['cost_diff_net_grosze'])) }}
                                                    @if ($row['cost_diff_percent'] !== null)
                                                        ({{ number_format($row['cost_diff_percent'], 1, ',', ' ') }}%)
                                                    @endif
                                                </div>
                                            @else
                                                <div class="ksef-meta">Bez zmian (0,00 zł)</div>
                                            @endif
                                        @elseif ($row['target'] === '')
                                            <span class="ksef-meta">Wybierz pozycję, aby porównać</span>
                                        @else
                                            <span class="ksef-meta">Pierwsza dostawa</span>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="grid gap-2">
                                            <div>
                                                <label for="retail-{{ $index }}" class="ksef-meta">Cena det. brutto (zł)</label>
                                                <input
                                                    id="retail-{{ $index }}"
                                                    type="text"
                                                    wire:model="lines.{{ $index }}.retail_price_zl"
                                                    class="ksef-input ksef-input-sm"
                                                    placeholder="{{ $row['current_retail_price_grosze'] !== null ? number_format($row['current_retail_price_grosze'] / 100, 2, ',', '') : 'opcjonalnie' }}"
                                                >
                                            </div>
                                            <div>
                                                <label for="expires-{{ $index }}" class="ksef-meta">Data ważności</label>
                                                <input
                                                    id="expires-{{ $index }}"
                                                    type="date"
                                                    wire:model="lines.{{ $index }}.expires_at"
                                                    class="ksef-input"
                                                >
                                            </div>
                                            <label class="ksef-check">
                                                <input type="checkbox" wire:model="lines.{{ $index }}.to_quarantine">
                                                <span class="ksef-meta">Na kwarantannę</span>
                                            </label>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div aria-live="polite" aria-atomic="true">
                    @if ($submitError !== null)
                        <div class="ksef-alert ksef-alert--error" role="alert">{{ $submitError }}</div>
                    @endif
                </div>

                <div class="ksef-row">
                    <button
                        type="button"
                        class="ksef-btn"
                        wire:click="confirmDelivery"
                        wire:loading.attr="disabled"
                        @disabled($unmatchedCount > 0)
                    >
                        Zatwierdź i przyjmij dostawę PZ
                    </button>
                    @if ($unmatchedCount > 0)
                        <span class="ksef-meta">Dopasuj wszystkie pozycje ({{ $unmatchedCount }} pozostało), aby zatwierdzić dostawę.</span>
                    @endif
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
