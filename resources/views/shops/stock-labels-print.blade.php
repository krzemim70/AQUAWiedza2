<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Etykiety EAN — {{ $shop->name }}</title>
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
            gap: .75rem 1.25rem;
            justify-content: space-between;
            margin: 0 auto 1.25rem;
            max-width: 68rem;
            padding: 1rem 1.25rem;
        }
        .toolbar-actions {
            align-items: center;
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
        .btn:focus-visible, input:focus-visible, select:focus-visible {
            outline: 3px solid var(--focus);
            outline-offset: 2px;
        }
        .options-form {
            align-items: center;
            display: flex;
            flex-wrap: wrap;
            gap: .5rem .75rem;
        }
        .options-form label {
            font-size: .875rem;
            font-weight: 500;
        }
        .options-form input, .options-form select {
            border: 1px solid var(--line);
            border-radius: .5rem;
            min-height: 2.75rem;
            padding: .35rem .6rem;
        }
        .sheet {
            display: grid;
            gap: .75rem;
            grid-template-columns: repeat(auto-fill, minmax(17rem, 1fr));
            margin: 0 auto;
            max-width: 68rem;
        }
        .label-card {
            background: #fff;
            border: 1px solid var(--line);
            border-radius: .75rem;
            break-inside: avoid;
            display: grid;
            gap: .5rem;
            padding: .9rem 1rem;
        }
        .label-head {
            display: flex;
            gap: .5rem;
            justify-content: space-between;
            align-items: baseline;
        }
        .label-title {
            font-size: 1rem;
            font-weight: 700;
            line-height: 1.25;
            margin: 0;
        }
        .label-price {
            font-size: 1.15rem;
            font-weight: 800;
            white-space: nowrap;
        }
        .label-meta {
            color: var(--muted);
            font-size: .78rem;
            line-height: 1.35;
            margin: 0;
        }
        .label-barcode {
            align-items: center;
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding-top: .25rem;
        }
        .label-barcode svg {
            height: auto;
            max-width: 100%;
        }
        @media print {
            body {
                background: #fff;
                padding: 0;
            }
            .toolbar {
                display: none;
            }
            .sheet {
                gap: .4rem;
                grid-template-columns: repeat(3, 1fr);
                max-width: none;
            }
            .label-card {
                border: 1px dashed #9fb0ac;
                border-radius: 0;
                padding: .5rem .65rem;
            }
        }
    </style>
</head>
<body>
    <header class="toolbar">
        <div>
            <strong>Druk etykiet EAN — {{ $shop->name }}</strong>
            <p class="label-meta">Łącznie etykiet: {{ count($labels) }}. Użyj przycisku „Drukuj / Zapisz PDF” lub skrótu Ctrl+P.</p>
        </div>
        <div class="toolbar-actions">
            <form method="GET" action="{{ route('shop.backoffice.labels', $shop) }}" class="options-form">
                <input type="hidden" name="ids" value="{{ implode(',', $ids) }}">
                <label for="copies">Kopii:</label>
                <input id="copies" type="number" name="copies" min="1" max="50" value="{{ $copies }}">
                <label for="code_type">Kod:</label>
                <select id="code_type" name="code_type">
                    <option value="internal" @selected($codeType !== 'manufacturer')>Wewnętrzny 29…</option>
                    <option value="manufacturer" @selected($codeType === 'manufacturer')>Fabryczny EAN (gdy jest)</option>
                </select>
                <button type="submit" class="btn btn-secondary">Zastosuj</button>
            </form>
            <button type="button" class="btn" onclick="window.print()">Drukuj / Zapisz PDF</button>
            <a class="btn btn-secondary" href="{{ \App\Filament\Shop\Resources\StockItems\StockItemResource::getUrl('index', panel: 'shop', tenant: $shop) }}">Wróć do kartoteki</a>
        </div>
    </header>

    <main class="sheet">
        @foreach ($labels as $entry)
            @php
                /** @var \App\Domain\Shops\Models\StockItem $item */
                $item = $entry['item'];
            @endphp
            <article class="label-card">
                <div class="label-head">
                    <h1 class="label-title">
                        {{ $item->name }}@if ($item->variant !== '') ({{ $item->variant }})@endif
                    </h1>
                    <span class="label-price">{{ \App\Filament\Shop\Support::money($item->retail_price_grosze) }}</span>
                </div>

                @if ($entry['catalog_meta']['latin'])
                    <p class="label-meta"><em>{{ $entry['catalog_meta']['latin'] }}</em></p>
                @endif

                @if ($entry['catalog_meta']['params'] !== [])
                    <p class="label-meta">{{ implode(' · ', $entry['catalog_meta']['params']) }}</p>
                @endif

                <p class="label-meta">
                    {{ $item->location->name }} · j.m. {{ $item->unit->label() }} · VAT {{ $item->vat_rate->label() }}
                    @if ($item->sku) · SKU: {{ $item->sku }}@endif
                </p>

                <div class="label-barcode">
                    @if ($entry['barcode_svg'] !== null)
                        {!! $entry['barcode_svg'] !!}
                    @else
                        <code>{{ $entry['barcode'] }}</code>
                    @endif
                </div>
            </article>
        @endforeach
    </main>
</body>
</html>
