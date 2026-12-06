<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Arkusz spisu z natury: {{ $stocktake->name }} | {{ $shop->name }}</title>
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
            font-size: 1.4rem;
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
            font-size: .875rem;
            margin: 1rem 0;
            padding: .75rem 1rem;
        }
        .summary-grid {
            display: grid;
            gap: .75rem;
            grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
            margin: 1rem 0 1.25rem;
        }
        .summary-box {
            border: 1px solid var(--line);
            border-radius: .65rem;
            padding: .7rem .9rem;
        }
        .summary-label {
            color: var(--muted);
            font-size: .78rem;
        }
        .summary-val {
            font-size: 1.05rem;
            font-weight: 700;
            margin-top: .15rem;
        }
        table {
            border-collapse: collapse;
            margin-top: .75rem;
            width: 100%;
        }
        th, td {
            border-bottom: 1px solid var(--line);
            font-size: .84rem;
            padding: .5rem .4rem;
            text-align: left;
            vertical-align: top;
        }
        th.num, td.num {
            text-align: right;
            white-space: nowrap;
        }
        tfoot td {
            border-top: 2px solid var(--ink);
            font-weight: 700;
        }
        .diff-neg { color: #943432; font-weight: 600; }
        .diff-pos { color: #176b68; font-weight: 600; }
        .signatures {
            display: grid;
            gap: 2rem;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            margin-top: 3rem;
        }
        .sig-box {
            border-top: 1px solid var(--muted);
            color: var(--muted);
            font-size: .8rem;
            padding-top: .4rem;
            text-align: center;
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
    @php
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
    @endphp
    <header class="toolbar">
        <strong>Arkusz spisu z natury: {{ $stocktake->name }}</strong>
        <div class="toolbar-actions">
            <button type="button" class="btn" onclick="window.print()">Drukuj / Zapisz PDF</button>
            <a class="btn btn-secondary" href="{{ route('shop.backoffice.stocktake-csv', ['shop' => $shop, 'stocktake' => $stocktake]) }}">Pobierz CSV dla księgowej</a>
            <a class="btn btn-secondary" href="{{ \App\Filament\Shop\Resources\Stocktakes\StocktakeResource::getUrl('view', ['record' => $stocktake], panel: 'shop', tenant: $shop) }}">Wróć do spisu</a>
        </div>
    </header>

    <main class="doc">
        <div class="doc-head">
            <div>
                <h1>Arkusz spisu z natury: {{ $stocktake->name }}</h1>
                <p class="meta">Sklep: {{ $shop->name }} · NIP: {{ $shop->nip }}</p>
                <p class="meta">
                    Placówka: {{ $stocktake->location !== null ? $stocktake->location->name.' ('.$stocktake->location->city.')' : 'Cały sklep (wszystkie placówki)' }}
                    · Zakres: {{ $stocktake->scopeLabel() }}
                </p>
            </div>
            <div>
                <p class="meta">Data spisu: <strong>{{ $stocktake->stocktake_date->format('d.m.Y') }}</strong> · Stan: <strong>{{ $stocktake->state->label() }}</strong></p>
                <p class="meta">Otworzył: {{ $stocktake->opener->name ?? 'brak danych' }} ({{ $stocktake->opened_at->copy()->timezone($tz)->format('d.m.Y H:i') }})</p>
                <p class="meta">
                    Zamknął:
                    @if ($stocktake->closed_at !== null)
                        {{ $stocktake->closer->name ?? 'brak danych' }} ({{ $stocktake->closed_at->copy()->timezone($tz)->format('d.m.Y H:i') }})
                    @else
                        brak danych
                    @endif
                </p>
            </div>
        </div>

        <p class="disclaimer">
            <strong>{{ $disclaimer }}</strong>
            Arkusz ma charakter operacyjny i pomocniczy dla biura rachunkowego. Wycena po ostatniej cenie zakupu netto z partii lub dostawy.
        </p>

        @if ($stocktake->note !== null && $stocktake->note !== '')
            <p class="meta">Uwagi do spisu: {{ $stocktake->note }}</p>
        @endif

        <section class="summary-grid" aria-label="Podsumowanie spisu z natury">
            <div class="summary-box">
                <div class="summary-label">Pozycje w arkuszu</div>
                <div class="summary-val">{{ $totals['items_count'] }} (policzono: {{ $totals['counted_items_count'] }})</div>
            </div>
            <div class="summary-box">
                <div class="summary-label">Suma policzonych ilości</div>
                <div class="summary-val">{{ $totals['counted_qty'] }}</div>
            </div>
            <div class="summary-box">
                <div class="summary-label">Wartość spisu netto</div>
                <div class="summary-val">{{ \App\Filament\Shop\Support::money($totals['valuation_net_grosze']) }}</div>
            </div>
            <div class="summary-box">
                <div class="summary-label">Wartość różnic netto</div>
                <div class="summary-val">{{ \App\Filament\Shop\Support::money($totals['diff_value_net_grosze']) }}</div>
            </div>
        </section>

        <table>
            <thead>
                <tr>
                    <th scope="col">Lp.</th>
                    <th scope="col">Pozycja i kod</th>
                    <th scope="col">Jm.</th>
                    <th scope="col" class="num">Księgowa (otwarcie)</th>
                    <th scope="col" class="num">Ruchy</th>
                    <th scope="col" class="num">Policzona</th>
                    <th scope="col" class="num">Różnica</th>
                    <th scope="col" class="num">Cena zakupu netto</th>
                    <th scope="col" class="num">Wartość netto</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    @php
                        $line = $row['line'];
                        $item = $line->stockItem;
                        $diff = $row['diff_qty'];
                    @endphp
                    <tr>
                        <td>{{ $row['lp'] }}</td>
                        <td>
                            <strong>{{ $item->name }}</strong>
                            @if ($item->variant !== '')
                                ({{ $item->variant }})
                            @endif
                            <div class="meta">
                                {{ $item->internal_ean13 ?: 'brak danych' }}
                                @if ($item->ean !== null)
                                    · EAN: {{ $item->ean }}
                                @endif
                            </div>
                            @if ($line->note !== null && $line->note !== '')
                                <div class="meta">Uwaga: {{ $line->note }}</div>
                            @endif
                        </td>
                        <td>{{ $item->unit->label() }}</td>
                        <td class="num">{{ $row['expected_qty'] }}</td>
                        <td class="num">{{ $row['movements_qty'] === 0 ? '0' : sprintf('%+d', $row['movements_qty']) }}</td>
                        <td class="num">{{ $row['counted_qty'] !== null ? $row['counted_qty'] : 'brak danych' }}</td>
                        <td class="num @if ($diff !== null && $diff < 0) diff-neg @elseif ($diff !== null && $diff > 0) diff-pos @endif">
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
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="3">Razem ({{ $totals['items_count'] }} poz.)</td>
                    <td class="num">{{ $totals['expected_qty'] }}</td>
                    <td class="num">{{ $totals['movements_qty'] === 0 ? '0' : sprintf('%+d', $totals['movements_qty']) }}</td>
                    <td class="num">{{ $totals['counted_qty'] }}</td>
                    <td class="num">{{ $totals['diff_qty'] === 0 ? '0' : sprintf('%+d', $totals['diff_qty']) }}</td>
                    <td></td>
                    <td class="num">{{ \App\Filament\Shop\Support::money($totals['valuation_net_grosze']) }}</td>
                </tr>
            </tfoot>
        </table>

        <div class="signatures">
            <div class="sig-box">
                Data i podpis osoby sporządzającej spis
                @if ($stocktake->opener !== null)
                    <br>{{ $stocktake->opener->name }}
                @endif
            </div>
            <div class="sig-box">
                Data i podpis osoby zatwierdzającej (właściciel / kierownik)
                @if ($stocktake->closer !== null)
                    <br>{{ $stocktake->closer->name }}
                @endif
            </div>
        </div>
    </main>
</body>
</html>
