<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\GenerateLossProtocol;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\RecordCounterSale;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Actions\ResolveBarcodeScan;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Actions\VoidCounterSale;
use App\Domain\Shops\Actions\WatchRecord;
use App\Domain\Shops\Contracts\ShopStock;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\GenerateLossProtocolData;
use App\Domain\Shops\Data\LossProtocol;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Data\VoidCounterSaleData;
use App\Domain\Shops\Models\CounterSale;
use App\Domain\Shops\Models\CounterSalePaymentMethod;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\VatRate;
use App\Domain\Shops\Notifications\RecordAvailableNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-06-10 12:00:00');
    app(ImportPackage::class)->handle(kbPackage());
});

afterEach(fn () => Carbon::setTestNow());

it('deducts counter sale via FEFO, skips expired batches, updates Offer.free_qty and protects reserved_qty', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    $staff = staffOf($shop, $owner);
    [, $outsider] = openShop('7740001454', 'Obcy sklep');
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);

    // Bez akceptacji umowy powierzenia RODO sprzedaż z lady jest zablokowana
    expect(fn () => app(RecordCounterSale::class)->handle($owner, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData(stockItemId: 1, qty: 1)],
    )))->toThrow(AuthorizationException::class);

    app(AcceptShopDpa::class)->handle($owner, $shop);

    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pokarm granulowany',
        area: Area::Fauna,
        legacyId: $faunaId,
        ean: '5901234567893',
        vatRate: VatRate::Rate5,
        retailPriceGrosze: 2100,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));

    // Przyjmujemy partię przeterminowaną (wczoraj), krótszą ważną (za 5 dni) oraz dłuższą ważną (za 30 dni)
    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/01',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $item->id,
                qty: 2,
                unitCostNetGrosze: 900,
                expiresAt: Carbon::parse('2026-06-09'),
                batchCode: 'BATCH-EXPIRED',
            ),
            new DeliveryLineData(
                stockItemId: $item->id,
                qty: 4,
                unitCostNetGrosze: 1000,
                expiresAt: Carbon::parse('2026-06-15'),
                batchCode: 'BATCH-SOON',
            ),
            new DeliveryLineData(
                stockItemId: $item->id,
                qty: 6,
                unitCostNetGrosze: 1100,
                expiresAt: Carbon::parse('2026-07-10'),
                batchCode: 'BATCH-LATER',
            ),
        ],
    ));

    // Zamówienie klienta blokuje 3 szt. w reserved_qty (sellable_qty spada z 12 do 9; 2 z tych 9 są przeterminowane -> ważnych jest 7)
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 3);
    $order = app(SubmitCart::class)->handle($buyer, 'cart-counter-reserve-001', '+48 600 100 200', livingNoticeAccepted: true)[0];
    app(ApproveOrder::class)->handle($owner, $order);

    expect($item->refresh()->sellable_qty)->toBe(9)
        ->and($item->reserved_qty)->toBe(3)
        ->and($offer->refresh()->free_qty)->toBe(9)
        ->and($offer->reserved_qty)->toBe(3);

    $recordSale = app(RecordCounterSale::class);

    // Próba sprzedaży 8 szt. (gdy tylko 7 szt. nie jest przeterminowane) zostaje zablokowana
    expect(fn () => $recordSale->handle($staff, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData(stockItemId: $item->id, qty: 8)],
    )))->toThrow(ValidationException::class);

    // Próba przez osobę spoza sklepu jest zablokowana
    expect(fn () => $recordSale->handle($outsider, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData(stockItemId: $item->id, qty: 1)],
    )))->toThrow(AuthorizationException::class);

    // Sprzedaż 5 szt. (idempotentnie) zdejmuje 4 szt. z BATCH-SOON i 1 szt. z BATCH-LATER, omijając BATCH-EXPIRED i nie ruszając reserved_qty
    $saleData = new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData(stockItemId: $item->id, qty: 5)],
        paymentMethod: CounterSalePaymentMethod::Card,
        idempotencyKey: 'counter-sale-fefo-001',
    );
    $sale = $recordSale->handle($staff, $shop, $saleData);
    $saleRepeat = $recordSale->handle($staff, $shop, $saleData);

    $batchExpired = StockBatch::where('batch_code', 'BATCH-EXPIRED')->sole();
    $batchSoon = StockBatch::where('batch_code', 'BATCH-SOON')->sole();
    $batchLater = StockBatch::where('batch_code', 'BATCH-LATER')->sole();

    expect($sale->id)->toBe($saleRepeat->id)
        ->and(CounterSale::where('shop_id', $shop->id)->count())->toBe(1)
        ->and($sale->sale_no)->toBe('SL/2026/06/0001')
        ->and($sale->total_gross_grosze)->toBe(5 * 2100)
        ->and($sale->cost_net_grosze)->toBe(4 * 1000 + 1 * 1100)
        ->and($batchExpired->remaining_sellable_qty)->toBe(2)
        ->and($batchSoon->remaining_sellable_qty)->toBe(0)
        ->and($batchLater->remaining_sellable_qty)->toBe(5)
        ->and($item->refresh()->sellable_qty)->toBe(4)
        ->and($item->reserved_qty)->toBe(3)
        ->and($offer->refresh()->free_qty)->toBe(4)
        ->and($offer->reserved_qty)->toBe(3)
        ->and(StockMovement::where('stock_item_id', $item->id)->where('kind', 'counter_sale')->count())->toBe(1);
});

it('computes multi-rate PTU summary accurately and restores batches and offer once on VoidCounterSale', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop();
    $staff = staffOf($shop, $owner);
    app(AcceptShopDpa::class)->handle($owner, $shop);
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);
    $saveItem = app(SaveStockItem::class);

    $item8 = $saveItem->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        area: Area::Fauna,
        legacyId: $faunaId,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 1080,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));
    $item5 = $saveItem->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pokarm płatkowy',
        vatRate: VatRate::Rate5,
        retailPriceGrosze: 1050,
        sellableQty: 4,
        lastCostNetGrosze: 600,
    ));
    $item23 = $saveItem->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Filtr kaskadowy',
        vatRate: VatRate::Rate23,
        retailPriceGrosze: 12300,
        sellableQty: 2,
        lastCostNetGrosze: 7000,
    ));
    $itemZw = $saveItem->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Usługa cięcia skały',
        vatRate: VatRate::Exempt,
        retailPriceGrosze: 2500,
        sellableQty: 3,
        lastCostNetGrosze: 0,
    ));

    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/05',
        issuedOn: Carbon::parse('2026-06-10'),
        lines: [
            new DeliveryLineData(
                stockItemId: $item8->id,
                qty: 2,
                unitCostNetGrosze: 500,
                batchCode: 'NEON-LOT-1',
            ),
        ],
    ));

    $sale = app(RecordCounterSale::class)->handle($staff, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [
            new CounterSaleLineData($item8->id, 2),
            new CounterSaleLineData($item5->id, 1),
            new CounterSaleLineData($item23->id, 1),
            new CounterSaleLineData($itemZw->id, 1),
        ],
        paymentMethod: CounterSalePaymentMethod::Blik,
    ));

    expect($sale->total_gross_grosze)->toBe(2 * 1080 + 1050 + 12300 + 2500)
        ->and($sale->vat_summary['23'])->toEqual([
            'rate' => '23',
            'label' => '23%',
            'gross_grosze' => 12300,
            'net_grosze' => 10000,
            'vat_grosze' => 2300,
        ])
        ->and($sale->vat_summary['8'])->toEqual([
            'rate' => '8',
            'label' => '8%',
            'gross_grosze' => 2160,
            'net_grosze' => 2000,
            'vat_grosze' => 160,
        ])
        ->and($sale->vat_summary['5'])->toEqual([
            'rate' => '5',
            'label' => '5%',
            'gross_grosze' => 1050,
            'net_grosze' => 1000,
            'vat_grosze' => 50,
        ])
        ->and($sale->vat_summary['zw'])->toEqual([
            'rate' => 'zw',
            'label' => 'zw',
            'gross_grosze' => 2500,
            'net_grosze' => 2500,
            'vat_grosze' => 0,
        ])
        ->and($item8->refresh()->sellable_qty)->toBe(0)
        ->and($offer->refresh()->free_qty)->toBe(0);

    $neonBatch = StockBatch::where('batch_code', 'NEON-LOT-1')->sole();
    expect($neonBatch->remaining_sellable_qty)->toBe(0);

    $watcher = aquarist();
    app(WatchRecord::class)->handle($watcher, Area::Fauna, $faunaId);

    // Storno jednorazowo i idempotentnie przywraca partie, stany i ofertę oraz powiadamia obserwujących
    $voidAction = app(VoidCounterSale::class);
    $voided = $voidAction->handle($owner, $sale, new VoidCounterSaleData('Pomyłka przy nabijaniu', 'void-001'));
    $voidedRepeat = $voidAction->handle($owner, $sale, new VoidCounterSaleData('Ponowna próba'));

    Notification::assertSentTo($watcher, RecordAvailableNotice::class);

    expect($voided->isVoided())->toBeTrue()
        ->and($voidedRepeat->id)->toBe($voided->id)
        ->and($neonBatch->refresh()->remaining_sellable_qty)->toBe(2)
        ->and($item8->refresh()->sellable_qty)->toBe(2)
        ->and($item5->refresh()->sellable_qty)->toBe(4)
        ->and($item23->refresh()->sellable_qty)->toBe(2)
        ->and($itemZw->refresh()->sellable_qty)->toBe(3)
        ->and($offer->refresh()->free_qty)->toBe(2)
        ->and(StockMovement::where('shop_id', $shop->id)->where('kind', 'counter_sale_void')->count())->toBe(4);
});

it('distinguishes order EANs from internal 29... EANs and manufacturer EANs, and serves printable HTML/CSV views', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep A');
    [$otherShop, $otherOwner, $otherLocation] = openShop('7740001454', 'Sklep B');
    app(AcceptShopDpa::class)->handle($owner, $shop);
    app(AcceptShopDpa::class)->handle($otherOwner, $otherShop);
    $faunaId = faunaIds(1)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 0);
    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        area: Area::Fauna,
        legacyId: $faunaId,
        ean: '5901234567893',
        unit: StockUnit::Pcs,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 950,
        sellableQty: 10,
        lastCostNetGrosze: 400,
        minQty: 15,
        linkOfferId: $offer->id,
    ));

    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 2);
    $order = app(SubmitCart::class)->handle($buyer, 'cart-scan-001', '+48 600 100 200', livingNoticeAccepted: true)[0];
    $order = app(ApproveOrder::class)->handle($owner, $order);

    $scanner = app(ResolveBarcodeScan::class);

    $orderScan = $scanner->handle($owner, $shop, (string) $order->ean13, $location->id);
    $internalScan = $scanner->handle($owner, $shop, (string) $item->internal_ean13, $location->id);
    $manufacturerScan = $scanner->handle($owner, $shop, '5901234567893', $location->id);
    $unknownScan = $scanner->handle($owner, $shop, '4000000000000', $location->id);
    $crossShopOrderScan = $scanner->handle($otherOwner, $otherShop, (string) $order->ean13, $otherLocation->id);

    expect($orderScan->kind)->toBe('order')
        ->and($orderScan->found)->toBeTrue()
        ->and($orderScan->orderId)->toBe($order->id)
        ->and($internalScan->kind)->toBe('internal_ean')
        ->and($internalScan->found)->toBeTrue()
        ->and($internalScan->stockItem?->id)->toBe($item->id)
        ->and($manufacturerScan->kind)->toBe('manufacturer_ean')
        ->and($manufacturerScan->found)->toBeTrue()
        ->and($manufacturerScan->stockItem?->id)->toBe($item->id)
        ->and($unknownScan->kind)->toBe('unknown')
        ->and($unknownScan->found)->toBeFalse()
        ->and($crossShopOrderScan->kind)->toBe('order')
        ->and($crossShopOrderScan->found)->toBeFalse();

    // Kontrakt ShopStock: stany minimalne oraz sprzedaże z lady + izolacja
    $contract = app(ShopStock::class);
    $lowStock = $contract->lowStockItemsForShop($owner, $shop->id);
    expect($lowStock)->toHaveCount(1)
        ->and($lowStock[0]->id)->toBe($item->id)
        ->and(fn () => $contract->counterSalesForShop($otherOwner, $shop->id))->toThrow(AuthorizationException::class);

    // Wydruk etykiety HTML z SVG EAN-13
    $labelsUrl = route('shop.backoffice.labels', ['shop' => $shop, 'item' => $item->id]);
    $this->actingAs($otherOwner)->get($labelsUrl)->assertForbidden();
    $this->actingAs($owner)->get($labelsUrl)
        ->assertOk()
        ->assertSee($item->name)
        ->assertSee((string) $item->internal_ean13)
        ->assertSee('<svg', false);

    // Wydruk protokołu strat RW HTML i CSV
    app(RecordStockLoss::class)->handle($owner, $item, new RecordStockLossData(
        sourcePool: StockLossPool::Sellable,
        qty: 1,
        reason: StockLossReason::MortalityTank,
    ));
    $protocol = app(GenerateLossProtocol::class)->handle($owner, $shop, new GenerateLossProtocolData(locationId: $location->id));

    $protocolUrl = route('shop.backoffice.loss-protocol', ['shop' => $shop, 'protocol' => $protocol->protocolNo]);
    $this->actingAs($otherOwner)->get($protocolUrl)->assertForbidden();
    $this->actingAs($owner)->get($protocolUrl)
        ->assertOk()
        ->assertSee($protocol->protocolNo)
        ->assertSee(LossProtocol::OPERATIONAL_DISCLAIMER);

    $this->actingAs($owner)->get($protocolUrl.'&format=csv')
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');
});
