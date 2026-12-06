@push('styles')
    <style>
        .cf-wrap {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.25rem;
            min-width: 0;
        }
        .cf-alert {
            border: 1px solid #cfd8d5;
            border-radius: .85rem;
            padding: .9rem 1.1rem;
        }
        .cf-alert--warn {
            background: #fffbeb;
            border-color: #b45309;
        }
        .cf-alert--info {
            background: #f3f8f6;
            border-color: #176b68;
        }
        .cf-card {
            background: #fff;
            border: 1px solid #e3e9e7;
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem;
        }
        .cf-filters {
            align-items: end;
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
        }
        .cf-field {
            display: grid;
            flex: 1 1 11rem;
            gap: .35rem;
            min-width: 0;
        }
        .cf-field label {
            font-size: .875rem;
            font-weight: 600;
        }
        .cf-input, .cf-select {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            width: 100%;
        }
        .cf-btn {
            align-items: center;
            background: #fff;
            border: 1px solid #566360;
            border-radius: 999px;
            color: #14201f;
            cursor: pointer;
            display: inline-flex;
            font-size: .875rem;
            font-weight: 600;
            gap: .4rem;
            justify-content: center;
            min-height: 2.75rem;
            padding: .5rem 1.1rem;
            text-decoration: none;
        }
        .cf-btn-primary {
            background: #14201f;
            border-color: transparent;
            color: #fff;
        }
        .cf-kpis {
            display: grid;
            gap: 1rem;
            grid-template-columns: repeat(auto-fit, minmax(13.5rem, 1fr));
        }
        .cf-kpi {
            background: #fff;
            border: 1px solid #e3e9e7;
            border-radius: 1rem;
            display: grid;
            gap: .25rem;
            padding: 1rem 1.15rem;
        }
        .cf-kpi-label {
            color: #566360;
            font-size: .825rem;
        }
        .cf-kpi-val {
            font-size: 1.35rem;
            font-weight: 700;
        }
        .cf-kpi-sub {
            color: #566360;
            font-size: .8rem;
        }
        .cf-grid-2 {
            display: grid;
            gap: 1.25rem;
            grid-template-columns: minmax(0, 1fr);
        }
        @media (min-width: 1024px) {
            .cf-grid-2 {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        .cf-table-wrap {
            overflow-x: auto;
        }
        .cf-table {
            border-collapse: collapse;
            width: 100%;
        }
        .cf-table th, .cf-table td {
            border-bottom: 1px solid #e3e9e7;
            font-size: .875rem;
            padding: .6rem .45rem;
            text-align: left;
            vertical-align: top;
        }
        .cf-table th.num, .cf-table td.num {
            text-align: right;
            white-space: nowrap;
        }
        .cf-wrap :focus-visible {
            outline: 3px solid #2f8f88;
            outline-offset: 2px;
        }
    </style>
@endpush

<x-filament-panels::page>
    <div class="cf-wrap">
        <div class="cf-alert cf-alert--warn" role="note">
            <strong>{{ $report->disclaimer }}</strong>
            To zestawienie pomocnicze dla właściciela sklepu oraz eksport dla biura rachunkowego. Nie stanowi KPiR, ewidencji ryczałtu, rejestrów VAT ani JPK.
        </div>

        @if (! $canWrite && $writeDecision !== null)
            <div class="cf-alert cf-alert--info" role="status" aria-live="polite">
                <strong>Tryb tylko do odczytu:</strong> {{ $writeDecision->message }}
                @if ($writeDecision->reason === 'dpa_required')
                    <a class="underline font-semibold" href="{{ $dpaUrl }}">Przejdź do umowy powierzenia RODO</a>
                @endif
            </div>
        @endif

        <section class="cf-card" aria-labelledby="cf-period-heading">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="cf-period-heading" class="text-base font-semibold">Okres i placówka</h2>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="cf-btn" wire:click="setCurrentMonth">Bieżący miesiąc</button>
                    <button type="button" class="cf-btn" wire:click="setPreviousMonth">Poprzedni miesiąc</button>
                    <button type="button" class="cf-btn" wire:click="setLast30Days">Ostatnie 30 dni</button>
                </div>
            </div>

            <div class="cf-filters">
                <div class="cf-field">
                    <label for="cf-from">Data od</label>
                    <input id="cf-from" type="date" wire:model.live="fromDate" class="cf-input">
                </div>
                <div class="cf-field">
                    <label for="cf-to">Data do</label>
                    <input id="cf-to" type="date" wire:model.live="toDate" class="cf-input">
                </div>
                <div class="cf-field">
                    <label for="cf-location">Placówka</label>
                    <select id="cf-location" wire:model.live="locationId" class="cf-select">
                        <option value="">Cały sklep (wszystkie placówki)</option>
                        @foreach ($locations as $loc)
                            <option value="{{ $loc->id }}">{{ $loc->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="flex flex-wrap gap-2">
                    <a href="{{ $csvUrl }}" class="cf-btn cf-btn-primary">Pobierz CSV dla księgowej</a>
                    <a href="{{ $printUrl }}" target="_blank" rel="noopener" class="cf-btn">Drukuj / PDF</a>
                </div>
            </div>
        </section>

        <section class="cf-kpis" aria-label="Podsumowanie finansowe okresu">
            <div class="cf-kpi">
                <span class="cf-kpi-label">Utarg skorygowany (brutto)</span>
                <span class="cf-kpi-val">{{ \App\Filament\Shop\Support::money($report->netSalesGrossGrosze) }}</span>
                <span class="cf-kpi-sub">
                    Sprzedaż: {{ \App\Filament\Shop\Support::money($report->salesGrossGrosze) }}
                    @if ($report->salesAdjustmentsGrossGrosze > 0)
                        · storna/zwroty: −{{ \App\Filament\Shop\Support::money($report->salesAdjustmentsGrossGrosze) }}
                    @endif
                </span>
            </div>

            <div class="cf-kpi">
                <span class="cf-kpi-label">Koszt własny sprzedanych towarów (COGS netto)</span>
                <span class="cf-kpi-val">{{ \App\Filament\Shop\Support::money($report->cogsNetGrosze) }}</span>
                <span class="cf-kpi-sub">
                    @if ($report->cogsMissingItemsCount > 0)
                        Brak ceny zakupu dla {{ $report->cogsMissingItemsCount }} poz. z zamówień.
                    @elseif ($report->cogsEstimated)
                        Lada wg partii FEFO; zamówienia wg ostatniego kosztu zakupu.
                    @else
                        Wyliczono dokładnie na podstawie partii FEFO.
                    @endif
                </span>
            </div>

            <div class="cf-kpi">
                <span class="cf-kpi-label">Marża handlowa szacunkowa</span>
                <span class="cf-kpi-val">
                    {{ \App\Filament\Shop\Support::money($report->grossMarginGrosze) }}
                    @if ($report->grossMarginPercent !== null)
                        ({{ number_format($report->grossMarginPercent, 1, ',', ' ') }}%)
                    @endif
                </span>
                <span class="cf-kpi-sub">
                    @if ($report->netSalesNetGrosze !== null)
                        Od przychodu netto {{ \App\Filament\Shop\Support::money($report->netSalesNetGrosze) }}.
                    @else
                        Część sprzedaży bez ustalonej stawki VAT (brutto).
                    @endif
                </span>
            </div>

            <div class="cf-kpi">
                <span class="cf-kpi-label">Straty RW, prowizje i koszty stałe</span>
                <span class="cf-kpi-val">{{ \App\Filament\Shop\Support::money($report->stockLossesNetGrosze + $report->platformCommissionGrossGrosze + $report->fixedCostsEffectiveGrosze) }}</span>
                <span class="cf-kpi-sub">
                    Straty RW: {{ \App\Filament\Shop\Support::money($report->stockLossesNetGrosze) }}
                    · Prowizja: {{ \App\Filament\Shop\Support::money($report->platformCommissionGrossGrosze) }}
                    · Stałe: {{ \App\Filament\Shop\Support::money($report->fixedCostsEffectiveGrosze) }}
                </span>
            </div>

            <div class="cf-kpi">
                <span class="cf-kpi-label">Szacunkowy wynik operacyjny</span>
                <span class="cf-kpi-val">{{ \App\Filament\Shop\Support::money($report->operatingResultGrosze) }}</span>
                <span class="cf-kpi-sub">Marża handlowa − straty RW − prowizja − koszty stałe</span>
            </div>

            <div class="cf-kpi">
                <span class="cf-kpi-label">Saldo przepływów (brutto)</span>
                <span class="cf-kpi-val">{{ \App\Filament\Shop\Support::money($report->cashflowBalanceGrosze) }}</span>
                <span class="cf-kpi-sub">
                    Wpływy: {{ \App\Filament\Shop\Support::money($report->totalIncomeGrossGrosze) }}
                    · Rozchody (z PZ): {{ \App\Filament\Shop\Support::money($report->totalExpenseGrossGrosze) }}
                </span>
            </div>

            <div class="cf-kpi">
                <span class="cf-kpi-label">Nieopłacone zobowiązania okresu</span>
                <span class="cf-kpi-val">{{ \App\Filament\Shop\Support::money($report->unpaidExpenseGrossGrosze) }}</span>
                <span class="cf-kpi-sub">
                    Dostawy PZ: {{ \App\Filament\Shop\Support::money($report->stockPurchaseUnpaidGrossGrosze) }} nieopłacone
                </span>
            </div>
        </section>

        <div class="cf-grid-2">
            <section class="cf-card" aria-labelledby="cf-vat-sales-heading">
                <h2 id="cf-vat-sales-heading" class="text-base font-semibold">Zestawienie VAT sprzedaży (pomniejszone o storna/zwroty)</h2>
                <div class="cf-table-wrap">
                    <table class="cf-table">
                        <thead>
                            <tr>
                                <th scope="col">Stawka PTU</th>
                                <th scope="col" class="num">Netto</th>
                                <th scope="col" class="num">Kwota VAT</th>
                                <th scope="col" class="num">Brutto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($report->salesVatByRate as $bucket)
                                <tr>
                                    <th scope="row">{{ $bucket['label'] }}</th>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($bucket['net_grosze']) }}</td>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($bucket['vat_grosze']) }}</td>
                                    <td class="num"><strong>{{ \App\Filament\Shop\Support::money($bucket['gross_grosze']) }}</strong></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="cf-kpi-sub">Brak sprzedaży ze stawkami VAT w tym okresie.</td>
                                </tr>
                            @endforelse
                            @if ($report->salesUnassignedVatGrossGrosze !== 0)
                                <tr>
                                    <th scope="row">Bez ustalonej stawki VAT</th>
                                    <td class="num">brak danych</td>
                                    <td class="num">brak danych</td>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($report->salesUnassignedVatGrossGrosze) }}</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="cf-card" aria-labelledby="cf-vat-exp-heading">
                <h2 id="cf-vat-exp-heading" class="text-base font-semibold">Zestawienie VAT zakupów (PZ) i kosztów</h2>
                <div class="cf-table-wrap">
                    <table class="cf-table">
                        <thead>
                            <tr>
                                <th scope="col">Stawka VAT</th>
                                <th scope="col" class="num">Netto</th>
                                <th scope="col" class="num">Kwota VAT</th>
                                <th scope="col" class="num">Brutto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($report->expenseVatByRate as $bucket)
                                <tr>
                                    <th scope="row">{{ $bucket['label'] }}</th>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($bucket['net_grosze']) }}</td>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($bucket['vat_grosze']) }}</td>
                                    <td class="num"><strong>{{ \App\Filament\Shop\Support::money($bucket['gross_grosze']) }}</strong></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="cf-kpi-sub">Brak kosztów ze stawkami VAT w tym okresie.</td>
                                </tr>
                            @endforelse
                            @if ($report->expenseUnassignedVatGrossGrosze > 0)
                                <tr>
                                    <th scope="row">Bez VAT / nieustalona stawka</th>
                                    <td class="num">brak danych</td>
                                    <td class="num">brak danych</td>
                                    <td class="num">{{ \App\Filament\Shop\Support::money($report->expenseUnassignedVatGrossGrosze) }}</td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <div class="cf-grid-2">
            <section class="cf-card" aria-labelledby="cf-cat-heading">
                <h2 id="cf-cat-heading" class="text-base font-semibold">Podział według kategorii operacyjnych</h2>
                <div class="cf-table-wrap">
                    <table class="cf-table">
                        <thead>
                            <tr>
                                <th scope="col">Kategoria</th>
                                <th scope="col">Kierunek</th>
                                <th scope="col" class="num">Wpisów</th>
                                <th scope="col" class="num">Brutto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($report->byCategory as $row)
                                <tr>
                                    <td>{{ $row['label'] }}</td>
                                    <td>{{ $row['direction'] === 'income' ? 'Przychód' : 'Rozchód / koszt' }}</td>
                                    <td class="num">{{ $row['count'] }}</td>
                                    <td class="num"><strong>{{ \App\Filament\Shop\Support::money($row['gross_grosze']) }}</strong></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="cf-kpi-sub">Brak wpisów w wybranym okresie.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="cf-card" aria-labelledby="cf-recent-heading">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="cf-recent-heading" class="text-base font-semibold">Ostatnie operacje w okresie</h2>
                    <a href="{{ $registerUrl }}" class="cf-btn">Wszystkie wpisy ({{ $report->entriesCount }})</a>
                </div>
                <div class="cf-table-wrap">
                    <table class="cf-table">
                        <thead>
                            <tr>
                                <th scope="col">Data</th>
                                <th scope="col">Kategoria</th>
                                <th scope="col">Opis</th>
                                <th scope="col" class="num">Brutto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($recentEntries as $entry)
                                <tr>
                                    <td>{{ $entry->occurred_on->format('d.m.Y') }}</td>
                                    <td>{{ $entry->category->label() }}</td>
                                    <td>{{ $entry->description }}</td>
                                    <td class="num">
                                        {{ $entry->direction === \App\Domain\Shops\Models\CashflowDirection::Expense ? '−' : '+' }}{{ \App\Filament\Shop\Support::money($entry->amount_gross_grosze) }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="cf-kpi-sub">Brak wpisów w wybranym okresie.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</x-filament-panels::page>
