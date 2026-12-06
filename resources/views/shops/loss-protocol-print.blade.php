<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Protokół strat {{ $protocolNo }} | {{ $shop->name }}</title>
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
            max-width: 68rem;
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
            max-width: 68rem;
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
            background: #f3f8f6;
            border: 1px solid var(--line);
            border-radius: .5rem;
            font-size: .85rem;
            margin: 1rem 0;
            padding: .75rem 1rem;
        }
        table {
            border-collapse: collapse;
            margin-top: 1rem;
            width: 100%;
        }
        th, td {
            border-bottom: 1px solid var(--line);
            font-size: .85rem;
            padding: .55rem .45rem;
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
    <header class="toolbar">
        <strong>Protokół strat (RW) {{ $protocolNo }}</strong>
        <div class="toolbar-actions">
            <button type="button" class="btn" onclick="window.print()">Drukuj / Zapisz PDF</button>
            <a class="btn btn-secondary" href="{{ route('shop.backoffice.loss-protocol', ['shop' => $shop, 'protocol' => $protocolNo, 'format' => 'csv']) }}">Pobierz CSV</a>
            <a class="btn btn-secondary" href="{{ \App\Filament\Shop\Resources\StockLosses\StockLossResource::getUrl('index', panel: 'shop', tenant: $shop) }}">Wróć do rejestru strat</a>
        </div>
    </header>

    <main class="doc">
        @php
            $tz = (string) config('app.display_timezone');
        @endphp
        <div class="doc-head">
            <div>
                <h1>Protokół strat magazynowych (RW) {{ $protocolNo }}</h1>
                <p class="meta">Sklep: {{ $shop->name }} · NIP: {{ $shop->nip }}</p>
                @if ($location !== null)
                    <p class="meta">Placówka: {{ $location->name }} ({{ $location->city }}, {{ $location->address }})</p>
                @endif
            </div>
            <div>
                <p class="meta">
                    Data wystawienia:
                    {{ $generatedAt ? $generatedAt->copy()->timezone($tz)->format('d.m.Y H:i') : 'brak danych' }}
                </p>
                <p class="meta">Liczba pozycji: {{ $losses->count() }}</p>
            </div>
        </div>

        <p class="disclaimer">{{ $disclaimer }}</p>

        <table>
            <thead>
                <tr>
                    <th scope="col">Lp.</th>
                    <th scope="col">Data zdarzenia</th>
                    <th scope="col">Pozycja</th>
                    <th scope="col">Pula</th>
                    <th scope="col">Powód</th>
                    <th scope="col">Partia / dokument</th>
                    <th scope="col" class="num">Ilość</th>
                    <th scope="col" class="num">Cena netto</th>
                    <th scope="col" class="num">Wartość netto</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($losses as $index => $loss)
                    @php
                        $allocations = $loss->batch_allocations ?? [];
                        $batchCode = $loss->batch->batch_code ?? ($allocations[0]['batch_code'] ?? null);
                        $originRef = $loss->batch->origin_doc_ref ?? ($allocations[0]['origin_doc_ref'] ?? null);
                    @endphp
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td>{{ $loss->occurred_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</td>
                        <td>
                            <strong>{{ $loss->stockItem->name }}</strong>
                            @if ($loss->stockItem->variant !== '')
                                ({{ $loss->stockItem->variant }})
                            @endif
                            @if ($loss->note)
                                <div class="meta">{{ $loss->note }}</div>
                            @endif
                            @if ($loss->disposal_note)
                                <div class="meta">Utylizacja: {{ $loss->disposal_note }}</div>
                            @endif
                        </td>
                        <td>{{ $loss->source_pool->label() }}</td>
                        <td>{{ $loss->reason_code->label() }}</td>
                        <td>
                            {{ $batchCode ?: 'brak danych' }}
                            @if ($originRef)
                                <div class="meta">{{ $originRef }}</div>
                            @endif
                            @if ($loss->order_id)
                                <div class="meta">Zamówienie #{{ $loss->order_id }}</div>
                            @endif
                        </td>
                        <td class="num">{{ $loss->qty }} {{ $loss->stockItem->unit->label() }}</td>
                        <td class="num">{{ \App\Filament\Shop\Support::money($loss->unit_cost_net_grosze) }}</td>
                        <td class="num">{{ \App\Filament\Shop\Support::money($loss->total_cost_net_grosze) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="6">Razem do protokołu {{ $protocolNo }}</td>
                    <td class="num">{{ $totalQty }}</td>
                    <td></td>
                    <td class="num">{{ \App\Filament\Shop\Support::money($totalNetGrosze) }}</td>
                </tr>
            </tfoot>
        </table>

        <div class="signatures">
            <div class="sig-box">Data i podpis osoby sporządzającej</div>
            <div class="sig-box">Data i podpis osoby zatwierdzającej (właściciel / kierownik)</div>
        </div>
    </main>
</body>
</html>
