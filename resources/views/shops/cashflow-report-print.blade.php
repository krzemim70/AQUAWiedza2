<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Zestawienie przychodów i rozchodów ({{ $report->fromDate }} do {{ $report->toDate }}) | {{ $shop->name }}</title>
    <style>
        :root {
            --ink: #14201f;
            --muted: #566360;
            --line: #cfd8d5;
            --focus: #2f8f88;
        }
        * { box-sizing: border-box; }
        body {
            background: #f3f8f6;
            color: var(--ink);
            font-family: Inter, system-ui, -apple-system, sans-serif;
            line-height: 1.45;
            margin: 0;
            padding: 1.25rem;
        }
        .toolbar {
            align-items: center;
            background: #fff;
            border: 1px solid var(--line);
            border-radius: 1rem;
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
            justify-content: space-between;
            margin: 0 auto 1.25rem;
            max-width: 72rem;
            padding: 1rem 1.25rem;
        }
        .toolbar-actions {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
        }
        .btn {
            align-items: center;
            background: var(--ink);
            border: 1px solid transparent;
            border-radius: 999px;
            color: #fff;
            cursor: pointer;
            display: inline-flex;
            font-size: .925rem;
            font-weight: 600;
            min-height: 2.75rem;
            padding: .5rem 1.25rem;
            text-decoration: none;
        }
        .btn-secondary {
            background: #fff;
            border-color: var(--muted);
            color: var(--ink);
        }
        .btn:focus-visible {
            outline: 3px solid var(--focus);
            outline-offset: 2px;
        }
        .doc {
            background: #fff;
            border: 1px solid var(--line);
            border-radius: 1rem;
            display: grid;
            gap: 1.25rem;
            margin: 0 auto;
            max-width: 72rem;
            padding: 2rem;
        }
        .doc-head {
            border-bottom: 2px solid var(--ink);
            display: flex;
            flex-wrap: wrap;
            gap: 1rem;
            justify-content: space-between;
            padding-bottom: 1rem;
        }
        .doc-head h1 {
            font-size: 1.35rem;
            margin: 0 0 .25rem;
        }
        .meta {
            color: var(--muted);
            font-size: .875rem;
            margin: 0;
        }
        .disclaimer {
            background: #fffbeb;
            border: 1px solid #b45309;
            border-radius: .65rem;
            font-size: .9rem;
            padding: .8rem 1rem;
        }
        .kpi-grid {
            display: grid;
            gap: .75rem;
            grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr));
        }
        .kpi {
            border: 1px solid var(--line);
            border-radius: .75rem;
            padding: .85rem 1rem;
        }
        .kpi-label {
            color: var(--muted);
            font-size: .8rem;
        }
        .kpi-val {
            font-size: 1.15rem;
            font-weight: 700;
            margin-top: .2rem;
        }
        h2 {
            font-size: 1.05rem;
            margin: 0 0 .5rem;
        }
        table {
            border-collapse: collapse;
            width: 100%;
        }
        th, td {
            border-bottom: 1px solid var(--line);
            font-size: .85rem;
            padding: .5rem .45rem;
            text-align: left;
            vertical-align: top;
        }
        th.num, td.num {
            text-align: right;
            white-space: nowrap;
        }
        @media print {
            body {
                background: #fff;
                padding: 0;
            }
            .toolbar {
                display: none;
            }
            .doc {
                border: 0;
                border-radius: 0;
                max-width: none;
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <header class="toolbar">
        <strong>Zestawienie operacyjne: {{ $report->fromDate }} do {{ $report->toDate }}</strong>
        <div class="toolbar-actions">
            <button type="button" class="btn" onclick="window.print()">Drukuj / Zapisz PDF</button>
            <a class="btn btn-secondary" href="{{ route('shop.backoffice.cashflow-csv', ['shop' => $shop, 'from' => $report->fromDate, 'to' => $report->toDate, 'location_id' => $report->locationId]) }}">Pobierz CSV dla księgowej</a>
            <a class="btn btn-secondary" href="{{ \App\Filament\Shop\Pages\CashflowReportPage::getUrl(panel: 'shop', tenant: $shop) }}">Wróć do panelu sklepu</a>
        </div>
    </header>

    <main class="doc">
        <div class="doc-head">
            <div>
                <h1>Zestawienie przychodów, rozchodów i marży operacyjnej</h1>
                <p class="meta">Sklep: {{ $shop->name }} · NIP: {{ $shop->nip }}</p>
                @if ($location !== null)
                    <p class="meta">Placówka: {{ $location->name }} ({{ $location->city }})</p>
                @else
                    <p class="meta">Zakres: cały sklep (wszystkie placówki)</p>
                @endif
            </div>
            <div>
                <p class="meta">Okres: {{ $report->fromDate }} do {{ $report->toDate }}</p>
                <p class="meta">Liczba wpisów: {{ $report->entriesCount }}</p>
            </div>
        </div>

        <div class="disclaimer">
            <strong>{{ $report->disclaimer }}</strong>
            Zestawienie ma charakter pomocniczy dla właściciela sklepu oraz biura rachunkowego. Nie zastępuje KPiR, ewidencji ryczałtu, rejestrów VAT ani JPK.
        </div>

        <section class="kpi-grid" aria-label="Kluczowe wskaźniki okresu">
            <div class="kpi">
                <div class="kpi-label">Utarg skorygowany (brutto)</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->netSalesGrossGrosze) }}</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Koszt własny towarów (COGS netto)</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->cogsNetGrosze) }}</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Marża handlowa szacunkowa</div>
                <div class="kpi-val">
                    {{ \App\Filament\Shop\Support::money($report->grossMarginGrosze) }}
                    @if ($report->grossMarginPercent !== null)
                        ({{ number_format($report->grossMarginPercent, 1, ',', ' ') }}%)
                    @endif
                </div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Straty magazynowe RW (netto)</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->stockLossesNetGrosze) }}</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Koszty stałe i prowizje</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->fixedCostsEffectiveGrosze + $report->platformCommissionGrossGrosze) }}</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Szacunkowy wynik operacyjny</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->operatingResultGrosze) }}</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Saldo przepływów (brutto)</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->cashflowBalanceGrosze) }}</div>
            </div>
            <div class="kpi">
                <div class="kpi-label">Nieopłacone zobowiązania</div>
                <div class="kpi-val">{{ \App\Filament\Shop\Support::money($report->unpaidExpenseGrossGrosze) }}</div>
            </div>
        </section>

        <section>
            <h2>Zestawienie VAT sprzedaży według stawek</h2>
            <table>
                <thead>
                    <tr>
                        <th scope="col">Stawka PTU / VAT</th>
                        <th scope="col" class="num">Netto</th>
                        <th scope="col" class="num">Kwota VAT</th>
                        <th scope="col" class="num">Brutto</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report->salesVatByRate as $bucket)
                        <tr>
                            <td>{{ $bucket['label'] }}</td>
                            <td class="num">{{ \App\Filament\Shop\Support::money($bucket['net_grosze']) }}</td>
                            <td class="num">{{ \App\Filament\Shop\Support::money($bucket['vat_grosze']) }}</td>
                            <td class="num"><strong>{{ \App\Filament\Shop\Support::money($bucket['gross_grosze']) }}</strong></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="meta">Brak sprzedaży ze stawkami VAT w wybranym okresie.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        @if ($report->expenseVatByRate !== [])
            <section>
                <h2>Zestawienie VAT zakupów i kosztów według stawek</h2>
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Stawka VAT</th>
                            <th scope="col" class="num">Netto</th>
                            <th scope="col" class="num">Kwota VAT</th>
                            <th scope="col" class="num">Brutto</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($report->expenseVatByRate as $bucket)
                            <tr>
                                <td>{{ $bucket['label'] }}</td>
                                <td class="num">{{ \App\Filament\Shop\Support::money($bucket['net_grosze']) }}</td>
                                <td class="num">{{ \App\Filament\Shop\Support::money($bucket['vat_grosze']) }}</td>
                                <td class="num"><strong>{{ \App\Filament\Shop\Support::money($bucket['gross_grosze']) }}</strong></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        <section>
            <h2>Zestawienie operacji w okresie</h2>
            <table>
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Kierunek</th>
                        <th scope="col">Kategoria</th>
                        <th scope="col">Opis</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="num">Netto</th>
                        <th scope="col" class="num">Brutto</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($entries as $entry)
                        <tr>
                            <td>{{ $entry->occurred_on->format('d.m.Y') }}</td>
                            <td>{{ $entry->direction->label() }}</td>
                            <td>{{ $entry->category->label() }}</td>
                            <td>{{ $entry->description }}</td>
                            <td>{{ $entry->isPaid() ? 'Opłacone' : 'Nieopłacone' }}</td>
                            <td class="num">{{ $entry->amount_net_grosze !== null ? \App\Filament\Shop\Support::money($entry->amount_net_grosze) : 'brak danych' }}</td>
                            <td class="num">{{ \App\Filament\Shop\Support::money($entry->amount_gross_grosze) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="meta">Brak wpisów w wybranym okresie.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </main>
</body>
</html>
