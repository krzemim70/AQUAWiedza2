<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\Models\VatRate;
use App\Filament\Shop\Pages\CounterSalePage;
use App\Filament\Shop\Resources\CounterSales\CounterSaleResource;
use App\Filament\Shop\Resources\CounterSales\Pages\ListCounterSales;
use App\Filament\Shop\Resources\CounterSales\Pages\ViewCounterSale;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Resources\Deliveries\Pages\ListDeliveries;
use App\Filament\Shop\Resources\StockItems\Pages\ListStockItems;
use App\Filament\Shop\Resources\StockItems\Pages\ViewStockItem;
use App\Filament\Shop\Resources\StockItems\StockItemResource;
use App\Filament\Shop\Resources\StockLosses\Pages\ListStockLosses;
use App\Filament\Shop\Resources\StockLosses\StockLossResource;
use App\Filament\Shop\Resources\Suppliers\Pages\ListSuppliers;
use App\Filament\Shop\Resources\Suppliers\SupplierResource;
use App\Filament\Shop\Widgets\BackofficeOverviewWidget;
use App\Filament\Shop\Widgets\ExpiringBatchesWidget;
use App\Filament\Shop\Widgets\LowStockItemsWidget;
use App\Filament\Shop\Widgets\QuarantineBatchesWidget;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-06-10 12:00:00');
    app(ImportPackage::class)->handle(kbPackage());
});

afterEach(fn () => Carbon::setTestNow());

it('gates backoffice Filament resources and pages via ShopBackofficeRead and ShopBackofficeWrite', function () {
    [$shop, $owner] = openShop();
    [, $outsider] = openShop('7740001454', 'Inny sklep');

    inShopPanel($shop, $owner);

    // Bez DPA: odczyt dozwolony, ale zapisy zablokowane
    expect(StockItemResource::canViewAny())->toBeTrue()
        ->and(SupplierResource::canViewAny())->toBeTrue()
        ->and(DeliveryResource::canViewAny())->toBeTrue()
        ->and(StockLossResource::canViewAny())->toBeTrue()
        ->and(CounterSaleResource::canViewAny())->toBeTrue()
        ->and(CounterSalePage::canAccess())->toBeTrue();

    Livewire::test(CounterSalePage::class)
        ->assertSee('Tryb tylko do odczytu');

    // Po wygaśnięciu okna odczytu (pilot_free = false) wszystkie zasoby i strona sprzedaży są zablokowane
    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
        'trial_days' => 10,
        'grace_days' => 5,
        'export_only_days' => 5,
    ]);
    Carbon::setTestNow('2026-07-10 12:00:00');

    expect(StockItemResource::canViewAny())->toBeFalse()
        ->and(CounterSalePage::canAccess())->toBeFalse();

    $this->actingAs($owner)
        ->get(CounterSalePage::getUrl(tenant: $shop))
        ->assertForbidden();

    $this->actingAs($outsider)
        ->get(CounterSalePage::getUrl(tenant: $shop))
        ->assertNotFound();
});

it('manages suppliers, stock items, deliveries, losses and widgets through Filament Shop panel', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    $staff = staffOf($shop, $owner);
    app(AcceptShopDpa::class)->handle($owner, $shop);
    $faunaId = faunaIds(1)[0];
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);

    inShopPanel($shop, $staff);

    // 1) Dostawcy
    Livewire::test(ListSuppliers::class)
        ->callAction('create', [
            'name' => 'Akwarystyka Hurt',
            'nip' => '7740001454',
            'email' => 'biuro@hurt.pl',
            'default_payment_days' => 14,
            'active' => true,
        ])
        ->assertHasNoActionErrors();

    $supplier = Supplier::where('shop_id', $shop->id)->sole();
    expect($supplier->name)->toBe('Akwarystyka Hurt');

    // 2) Kartoteka magazynu: dodanie pozycji i podpięcie do oferty
    Livewire::test(ListStockItems::class)
        ->callAction('create', [
            'location_id' => $location->id,
            'record' => "fauna:{$faunaId}",
            'name' => 'Neon Innesa L',
            'variant' => 'L',
            'unit' => 'pcs',
            'vat_rate' => '8',
            'retail_price' => '12.50',
            'sellable_qty' => 6,
            'quarantine_qty' => 4,
            'min_qty' => 10,
            'tracks_batches' => true,
            'active' => true,
        ])
        ->assertHasNoActionErrors();

    $item = StockItem::where('shop_id', $shop->id)->sole();

    Livewire::test(ViewStockItem::class, ['record' => $item->getKey()])
        ->callAction('linkOffer', ['offer_id' => $offer->id])
        ->assertHasNoActionErrors();

    expect($offer->refresh()->free_qty)->toBe(6);

    // 3) Dostawa PZ ręczna i import CSV
    Livewire::test(ListDeliveries::class)
        ->callAction('receive', [
            'location_id' => $location->id,
            'supplier_id' => $supplier->id,
            'doc_number' => 'FV/2026/06/100',
            'issued_on' => '2026-06-10',
            'lines' => [
                [
                    'stock_item_id' => $item->id,
                    'qty' => 5,
                    'unit_cost_net' => '5.00',
                    'expires_at' => '2026-06-25',
                    'to_quarantine' => false,
                    'batch_code' => 'BATCH-SHORT',
                    'update_offer_price' => false,
                ],
                [
                    'stock_item_id' => $item->id,
                    'qty' => 3,
                    'unit_cost_net' => '4.50',
                    'to_quarantine' => true,
                    'batch_code' => 'BATCH-KW',
                    'origin_doc_ref' => 'PLW/2026/99',
                    'update_offer_price' => false,
                ],
            ],
        ])
        ->assertHasNoActionErrors();

    $delivery = Delivery::where('shop_id', $shop->id)->sole();
    expect($delivery->doc_number)->toBe('FV/2026/06/100')
        ->and($item->refresh()->sellable_qty)->toBe(11)
        ->and($item->quarantine_qty)->toBe(7);

    $csvContent = "kod_ean;nazwa;ilosc;cena_zakupu_netto;vat;cena_detaliczna_brutto\n;Skała smocza (kg);8;12,00;23;29,90\n";
    $csvFile = UploadedFile::fake()->createWithContent('dostawa.csv', $csvContent);

    Livewire::test(ListDeliveries::class)
        ->callAction('importCsv', [
            'location_id' => $location->id,
            'doc_number' => 'FV/CSV/2026/01',
            'issued_on' => '2026-06-10',
            'csv_file' => $csvFile,
            'auto_create_stock_items' => true,
            'update_offer_prices' => true,
        ])
        ->assertHasNoActionErrors();

    expect(StockItem::where('shop_id', $shop->id)->where('name', 'Skała smocza (kg)')->exists())->toBeTrue();

    // 4) Straty RW i protokół RW
    Livewire::test(ListStockLosses::class)
        ->callAction('record', [
            'stock_item_id' => $item->id,
            'source_pool' => 'sellable',
            'qty' => 2,
            'reason_code' => 'mortality_tank',
            'note' => 'Śnięcie przy obchodzie',
        ])
        ->callAction('generateProtocol', [
            'location_id' => $location->id,
            'disposal_note' => 'Utylizacja',
        ])
        ->assertHasNoActionErrors();

    $loss = StockLoss::where('shop_id', $shop->id)->sole();
    expect($loss->protocol_no)->toBe('RW/2026/06/0001');

    // 5) Widżety pulpitu (statystyki, kwarantanna, krótka data ważności, braki < min_qty)
    $item->forceFill(['min_qty' => 50])->save();

    Livewire::test(BackofficeOverviewWidget::class)
        ->assertSee('W kwarantannie')
        ->assertSee('Braki poniżej minimum')
        ->assertSee('Krótka ważność (≤30 dni)');

    Livewire::test(ExpiringBatchesWidget::class)->assertSee('BATCH-SHORT');
    Livewire::test(QuarantineBatchesWidget::class)->assertSee('BATCH-KW');
    Livewire::test(LowStockItemsWidget::class)->assertSee('Neon Innesa L');
});

it('handles barcode scan differentiation, live PTU summary, sale recording and voiding on CounterSalePage and CounterSaleResource', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);
    $faunaId = faunaIds(1)[0];
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);

    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Krewetka Red Cherry',
        area: Area::Fauna,
        legacyId: $faunaId,
        ean: '5905556667774',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1080,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));

    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/50',
        issuedOn: Carbon::parse('2026-06-10'),
        lines: [new DeliveryLineData(stockItemId: $item->id, qty: 5, unitCostNetGrosze: 400)],
    ));

    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 1);
    $order = app(SubmitCart::class)->handle($buyer, 'cart-pos-scan-001', '+48 600 100 200', livingNoticeAccepted: true)[0];
    $order = app(ApproveOrder::class)->handle($owner, $order);

    inShopPanel($shop, $owner);

    // Skanowanie EAN zamówienia pokazuje odnośnik do zamówienia; skanowanie 29... oraz fabrycznego EAN dodaje towar do koszyka i zapisuje sprzedaż
    Livewire::test(CounterSalePage::class)
        ->set('barcodeInput', (string) $order->ean13)
        ->call('scanBarcode')
        ->assertSee("Otwórz zamówienie #{$order->id}")
        ->set('barcodeInput', (string) $item->internal_ean13)
        ->call('scanBarcode')
        ->set('barcodeInput', '5905556667774')
        ->call('scanBarcode')
        ->assertSee('21,60 zł')
        ->call('submitSale')
        ->assertHasNoErrors();

    $sale = CounterSale::where('shop_id', $shop->id)->sole();
    expect($sale->total_gross_grosze)->toBe(2160)
        ->and($sale->vat_summary['8']['vat_grosze'])->toBe(160)
        ->and($item->refresh()->sellable_qty)->toBe(2)
        ->and($item->reserved_qty)->toBe(1)
        ->and($offer->refresh()->free_qty)->toBe(2);

    // Lista i szczegóły paragonu z lady + storno z poziomu zasobu Filament
    Livewire::test(ListCounterSales::class)
        ->assertCanSeeTableRecords([$sale]);

    Livewire::test(ViewCounterSale::class, ['record' => $sale->getKey()])
        ->assertSee('21,60 zł')
        ->callAction('voidSale', ['reason' => 'Zwrot klienta przy ladzie'])
        ->assertHasNoActionErrors();

    expect($sale->refresh()->isVoided())->toBeTrue()
        ->and($item->refresh()->sellable_qty)->toBe(4)
        ->and($offer->refresh()->free_qty)->toBe(4);
});
