<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\RecordCounterSale;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Pages\CashflowReportPage;
use App\Filament\Shop\Resources\CashflowEntries\CashflowEntryResource;
use App\Filament\Shop\Resources\CashflowEntries\Pages\ListCashflowEntries;
use App\Filament\Shop\Widgets\CashflowMonthWidget;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-06-10 12:00:00');
    app(ImportPackage::class)->handle(kbPackage());
});

afterEach(fn () => Carbon::setTestNow());

it('gates CashflowReportPage, CashflowEntryResource and CashflowMonthWidget via ShopBackofficeRead/Write and isolates tenants', function () {
    [$shop, $owner] = openShop('5260250274', 'Sklep A');
    [, $outsider] = openShop('7740001454', 'Sklep B');

    inShopPanel($shop, $owner);

    // Bez DPA: odczyt działa, widoczna informacja o trybie tylko do odczytu i zastrzeżeniu nieksięgowym
    expect(CashflowReportPage::canAccess())->toBeTrue()
        ->and(CashflowEntryResource::canViewAny())->toBeTrue()
        ->and(CashflowMonthWidget::canView())->toBeTrue();

    Livewire::test(CashflowReportPage::class)
        ->assertSee('Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.')
        ->assertSee('Tryb tylko do odczytu');

    // Obcy sklep nie ma dostępu do panelu tego tenanta
    $this->actingAs($outsider)
        ->get(CashflowReportPage::getUrl(tenant: $shop))
        ->assertNotFound();

    // Po wygaśnięciu okna odczytu
    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
        'trial_days' => 5,
        'grace_days' => 2,
        'export_only_days' => 2,
    ]);
    Carbon::setTestNow('2026-06-30 12:00:00');

    expect(CashflowReportPage::canAccess())->toBeFalse()
        ->and(CashflowEntryResource::canViewAny())->toBeFalse()
        ->and(CashflowMonthWidget::canView())->toBeFalse();

    $this->actingAs($owner)
        ->get(CashflowReportPage::getUrl(tenant: $shop))
        ->assertForbidden();
});

it('manages manual costs, payment status, period filtering and widgets in Filament Shop panel', function () {
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep A');
    $staff = staffOf($shop, $owner);
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Grzałka 100W',
        vatRate: VatRate::Rate23,
        retailPriceGrosze: 12300,
        sellableQty: 0,
    ));

    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/77',
        issuedOn: Carbon::parse('2026-06-10'),
        lines: [new DeliveryLineData(stockItemId: $item->id, qty: 4, unitCostNetGrosze: 5000, vatRate: VatRate::Rate23)],
    ));

    app(RecordCounterSale::class)->handle($staff, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData($item->id, 1)],
    ));

    inShopPanel($shop, $staff);

    // Dodanie ręcznego kosztu na CashflowEntryResource i oznaczenie jako opłacone
    Livewire::test(ListCashflowEntries::class)
        ->assertSee('Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.')
        ->callAction('addExpense', [
            'category' => CashflowCategory::Rent->value,
            'location_id' => $location->id,
            'amount_gross' => '1000.00',
            'vat_rate' => VatRate::Rate23->value,
            'occurred_on' => '2026-06-10',
            'paid_now' => false,
            'description' => 'Czynsz za lokal',
        ])
        ->assertHasNoActionErrors();

    $rentEntry = CashflowEntry::where('shop_id', $shop->id)
        ->where('direction', CashflowDirection::Expense->value)
        ->where('category', CashflowCategory::Rent->value)
        ->sole();

    expect($rentEntry->amount_gross_grosze)->toBe(100000)
        ->and($rentEntry->paid_at)->toBeNull();

    Livewire::test(ListCashflowEntries::class)
        ->assertCanSeeTableRecords([$rentEntry])
        ->callTableAction('markPaid', $rentEntry)
        ->assertHasNoTableActionErrors();

    expect($rentEntry->refresh()->paid_at)->not->toBeNull();

    // Strona raportu i widżet pokazują kwoty okresu oraz zastrzeżenie nieksięgowe
    Livewire::test(CashflowReportPage::class)
        ->assertSee('Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.')
        ->assertSee('123,00 zł')
        ->assertSee('Czynsz za lokal')
        ->call('setPreviousMonth')
        ->assertSet('fromDate', '2026-05-01')
        ->assertSet('toDate', '2026-05-31')
        ->assertSee('Brak wpisów w wybranym okresie.');

    Livewire::test(CashflowMonthWidget::class)
        ->assertSee('Utarg w tym miesiącu')
        ->assertSee('123,00 zł')
        ->assertSee('Zestawienie pomocnicze (nie KPiR)');
});
