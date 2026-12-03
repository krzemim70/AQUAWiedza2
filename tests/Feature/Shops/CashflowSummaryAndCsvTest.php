<?php

use App\Domain\Shops\Backoffice\CashflowCsvExporter;
use App\Domain\Shops\Backoffice\CashflowSummaryCalculator;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Data\CashflowPeriodReport;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\VatRate;
use Illuminate\Support\Carbon;

function cfMakeEntry(
    CashflowDirection $direction,
    CashflowCategory $category,
    int $gross,
    ?int $net = null,
    ?VatRate $vatRate = null,
    ?array $vatSummary = null,
    string $occurredOn = '2026-06-10',
    bool $paid = true,
    string $description = 'Operacja testowa',
    ?string $sourceType = null,
    ?int $sourceId = null,
): CashflowEntry {
    $entry = new CashflowEntry([
        'shop_id' => 1,
        'location_id' => 1,
        'direction' => $direction,
        'category' => $category,
        'amount_gross_grosze' => $gross,
        'amount_net_grosze' => $net,
        'vat_rate' => $vatRate,
        'vat_summary' => $vatSummary,
        'occurred_on' => $occurredOn,
        'paid_at' => $paid ? Carbon::parse($occurredOn.' 12:00:00') : null,
        'source_type' => $sourceType,
        'source_id' => $sourceId,
        'description' => $description,
    ]);
    $entry->setRelation('location', new Location(['name' => 'Główna']));

    return $entry;
}

it('calculates period sums, VAT breakdown, margin and operating result deterministically', function () {
    $saleVat = VatCalculator::summarizePtu([
        ['vat_rate' => VatRate::Rate8, 'gross_grosze' => 2160],
        ['vat_rate' => VatRate::Rate23, 'gross_grosze' => 12300],
        ['vat_rate' => VatRate::Rate5, 'gross_grosze' => 1050],
        ['vat_rate' => VatRate::Exempt, 'gross_grosze' => 2500],
    ]);

    $voidVat = VatCalculator::summarizePtu([
        ['vat_rate' => VatRate::Rate5, 'gross_grosze' => 1050],
    ]);

    $entries = [
        cfMakeEntry(CashflowDirection::Income, CashflowCategory::CounterSale, 18010, 15500, null, $saleVat, description: 'SL/2026/06/0001', sourceType: 'counter_sale', sourceId: 1),
        cfMakeEntry(CashflowDirection::Expense, CashflowCategory::CounterSaleVoid, 1050, 1000, VatRate::Rate5, $voidVat, description: 'Storno SL/2026/06/0001', sourceType: 'counter_sale_void', sourceId: 2),
        cfMakeEntry(CashflowDirection::Income, CashflowCategory::OnlineOrder, 4920, 4000, VatRate::Rate23, description: 'Zamówienie #10', sourceType: 'online_order', sourceId: 10),
        cfMakeEntry(CashflowDirection::Expense, CashflowCategory::PlatformCommission, 200, null, null, description: 'Prowizja #10', sourceType: 'platform_commission', sourceId: 10),
        cfMakeEntry(CashflowDirection::Expense, CashflowCategory::StockPurchase, 24600, 20000, VatRate::Rate23, paid: false, description: 'PZ FV/01', sourceType: 'delivery', sourceId: 5),
        cfMakeEntry(CashflowDirection::Expense, CashflowCategory::StockLoss, 1500, 1500, description: 'Strata RW #1', sourceType: 'stock_loss', sourceId: 1),
        cfMakeEntry(CashflowDirection::Expense, CashflowCategory::Electricity, 1230, 1000, VatRate::Rate23, description: 'Prąd'),
    ];

    $report = CashflowSummaryCalculator::summarize(
        shopId: 1,
        fromDate: '2026-06-01',
        toDate: '2026-06-30',
        entries: $entries,
        cogsNetGrosze: 9000,
    );

    // Utarg skorygowany: 18010 + 4920 - 1050 = 21880 gr brutto; netto: 15500 + 4000 - 1000 = 18500 gr
    expect($report->salesGrossGrosze)->toBe(22930)
        ->and($report->salesAdjustmentsGrossGrosze)->toBe(1050)
        ->and($report->netSalesGrossGrosze)->toBe(21880)
        ->and($report->netSalesNetGrosze)->toBe(18500)
        ->and($report->salesVatTotalGrosze)->toBe(3380)
        ->and($report->salesVatByRate['23']['net_grosze'])->toBe(14000)
        ->and($report->salesVatByRate['23']['vat_grosze'])->toBe(3220)
        ->and($report->salesVatByRate['8']['vat_grosze'])->toBe(160)
        ->and(isset($report->salesVatByRate['5']))->toBeFalse()
        ->and($report->salesVatByRate['zw']['gross_grosze'])->toBe(2500)
        ->and($report->cogsNetGrosze)->toBe(9000)
        ->and($report->grossMarginGrosze)->toBe(9500)
        ->and($report->stockLossesNetGrosze)->toBe(1500)
        ->and($report->platformCommissionGrossGrosze)->toBe(200)
        ->and($report->fixedCostsGrossGrosze)->toBe(1230)
        ->and($report->fixedCostsEffectiveGrosze)->toBe(1000)
        ->and($report->operatingResultGrosze)->toBe(9500 - 1500 - 200 - 1000)
        ->and($report->stockPurchaseUnpaidGrossGrosze)->toBe(24600)
        ->and($report->unpaidExpenseGrossGrosze)->toBe(24600)
        ->and($report->disclaimer)->toBe(CashflowPeriodReport::OPERATIONAL_DISCLAIMER);
});

it('exports CSV with amounts in zloty with comma, VAT breakdown and non-accounting disclaimer', function () {
    $shop = new Shop(['name' => 'Sklep Akwa', 'nip' => '5260250274']);
    $vatSummary = VatCalculator::summarizePtu([
        ['vat_rate' => VatRate::Rate8, 'gross_grosze' => 1080],
        ['vat_rate' => VatRate::Rate23, 'gross_grosze' => 12300],
    ]);

    $entries = [
        cfMakeEntry(CashflowDirection::Income, CashflowCategory::CounterSale, 13380, 11000, null, $vatSummary, description: 'SL/2026/06/0001', sourceType: 'counter_sale', sourceId: 1),
        cfMakeEntry(CashflowDirection::Expense, CashflowCategory::Rent, 250000, 250000, null, description: 'Czynsz za czerwiec'),
    ];

    $report = CashflowSummaryCalculator::summarize(1, '2026-06-01', '2026-06-30', $entries, cogsNetGrosze: 6000);
    $csv = CashflowCsvExporter::export($shop, $report, $entries);

    expect($csv)->toContain(CashflowPeriodReport::OPERATIONAL_DISCLAIMER)
        ->and($csv)->toContain('Sklep Akwa')
        ->and($csv)->toContain('133,80')
        ->and($csv)->toContain('110,00')
        ->and($csv)->toContain('23,80')
        ->and($csv)->toContain('123,00;100,00;23,00;10,80;10,00;0,80')
        ->and($csv)->toContain('2500,00')
        ->and($csv)->toContain('VAT sprzedaż 23%')
        ->and($csv)->toContain('VAT sprzedaż 8%');
});
