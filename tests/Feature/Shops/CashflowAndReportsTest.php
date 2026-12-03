<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\BuildCashflowReport;
use App\Domain\Shops\Actions\BuildDailyReports;
use App\Domain\Shops\Actions\CancelInStockOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\DeleteCashflowEntry;
use App\Domain\Shops\Actions\HandlePaymentWebhook;
use App\Domain\Shops\Actions\MarkCashflowPaid;
use App\Domain\Shops\Actions\MarkDeliveryPaid;
use App\Domain\Shops\Actions\ProcessPaymentRefund;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\RecordCashflowEntry;
use App\Domain\Shops\Actions\RecordCounterSale;
use App\Domain\Shops\Actions\RecordStockLoss;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Actions\VoidCounterSale;
use App\Domain\Shops\CashflowRecorder;
use App\Domain\Shops\Contracts\ShopStock;
use App\Domain\Shops\Data\CancelInStockOrderData;
use App\Domain\Shops\Data\CounterSaleLineData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\RecordCashflowEntryData;
use App\Domain\Shops\Data\RecordCounterSaleData;
use App\Domain\Shops\Data\RecordStockLossData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Data\VoidCounterSaleData;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\Models\CashflowCategory;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\CounterSalePaymentMethod;
use App\Domain\Shops\Models\DailyReport;
use App\Domain\Shops\Models\InStockCancelReason;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockLossReason;
use App\Domain\Shops\Models\VatRate;
use App\Domain\Shops\Notifications\DailyReportNotice;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Http::preventStrayRequests();
    Carbon::setTestNow('2026-06-10 12:00:00');
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);
    app(FakePaymentGateway::class)->reset();
});

afterEach(fn () => Carbon::setTestNow());

it('records the full shop lifecycle automatically without duplicates and computes deterministic operating result', function () {
    Notification::fake();

    // Włączamy prowizję online 5% (500 bps), aby zweryfikować także wpisy prowizji i jej korekty przy zwrocie
    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
        'online_commission_enabled' => true,
        'online_commission_bps' => 500,
    ]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Akwa');
    app(AcceptShopDpa::class)->handle($owner, $shop);

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => "fake_merchant_{$shop->id}",
        'external_pos_id' => "fake_pos_{$shop->id}",
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'payout_iban_masked' => 'PL**...1234',
        'verified_at' => now(),
        'last_synced_at' => now(),
    ]);

    $faunaId = faunaIds(1)[0];
    $offer = app(PublishOffer::class)->handle(
        $owner,
        app(SaveOffer::class)->handle(
            $owner,
            $shop,
            new OfferData($location->id, Area::Fauna, $faunaId, '', 2160, now()->subHour(), now()->addDays(30), 0),
        ),
    );

    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        area: Area::Fauna,
        legacyId: $faunaId,
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 2160,
        sellableQty: 0,
        linkOfferId: $offer->id,
    ));

    // 1) Dostawa PZ: 10 szt. po 10,00 zł netto (VAT 8% -> 10,80 zł brutto; razem 108,00 zł brutto / 100,00 zł netto)
    $delivery = app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'FV/2026/06/01',
        issuedOn: Carbon::parse('2026-06-10'),
        dueOn: Carbon::parse('2026-06-24'),
        lines: [
            new DeliveryLineData(
                stockItemId: $item->id,
                qty: 10,
                unitCostNetGrosze: 1000,
                vatRate: VatRate::Rate8,
            ),
        ],
    ));

    $deliveryEntry = CashflowEntry::where('shop_id', $shop->id)
        ->where('source_type', CashflowEntry::SOURCE_DELIVERY)
        ->where('source_id', $delivery->id)
        ->sole();

    expect($deliveryEntry->paid_at)->toBeNull()
        ->and($deliveryEntry->amount_gross_grosze)->toBe(10800)
        ->and($deliveryEntry->amount_net_grosze)->toBe(10000);

    // Oznaczenie dostawy jako opłaconej aktualizuje wpis w rejestrze (bez duplikatu)
    app(MarkDeliveryPaid::class)->handle($owner, $delivery);
    app(MarkDeliveryPaid::class)->handle($owner, $delivery);

    expect(CashflowEntry::where('shop_id', $shop->id)->where('source_type', CashflowEntry::SOURCE_DELIVERY)->count())->toBe(1)
        ->and($deliveryEntry->refresh()->paid_at)->not->toBeNull();

    // 2) Sprzedaż z lady: 3 szt. * 21,60 zł = 64,80 zł brutto (60,00 zł netto, 4,80 zł VAT 8%, COGS 30,00 zł netto)
    $sale = app(RecordCounterSale::class)->handle($owner, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData($item->id, 3)],
        paymentMethod: CounterSalePaymentMethod::Cash,
        idempotencyKey: 'cf-sale-001',
    ));

    // Sprzedaż stornowana: 1 szt. * 21,60 zł = 21,60 zł brutto — storno zeruje jej wpływ na wynik i VAT
    $voidedSale = app(RecordCounterSale::class)->handle($owner, $shop, new RecordCounterSaleData(
        locationId: $location->id,
        lines: [new CounterSaleLineData($item->id, 1)],
        paymentMethod: CounterSalePaymentMethod::Card,
    ));
    app(VoidCounterSale::class)->handle($owner, $voidedSale, new VoidCounterSaleData('Pomyłka kasjera', 'void-cf-001'));

    // 3) Opłacone i odebrane zamówienie „Na stanie” online: 2 szt. * 21,60 zł = 43,20 zł brutto (40,00 zł netto, 3,20 zł VAT, prowizja 5% = 216 gr)
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 2);
    $order = app(SubmitCart::class)->handle($buyer, 'cf-cart-001', '+48 600 100 200', livingNoticeAccepted: true)[0];
    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'cf-intent-001');

    $gateway = app(FakePaymentGateway::class);
    $payload = json_encode([
        'event_id' => 'evt-paid-001',
        'provider_tx_id' => $intent->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => 'succeeded',
        'amount_grosze' => $order->total_grosze,
        'currency' => 'PLN',
        'occurred_at' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR);
    app(HandlePaymentWebhook::class)->handle('fake', $payload, [FakePaymentGateway::SIGNATURE_HEADER => $gateway->signWebhook($payload)]);

    $order->refresh();
    app(AdvanceOrder::class)->handle($owner, $order, OrderState::Ready);
    app(AdvanceOrder::class)->handle($owner, $order->refresh(), OrderState::PickedUp, $order->pickup_code_encrypted);

    // Ponowne wywołanie CashflowRecorder dla tego samego zamówienia nie tworzy duplikatu
    app(CashflowRecorder::class)->recordOrderPaid($order->refresh());
    app(CashflowRecorder::class)->recordCounterSale($sale);

    // 4) Drugie zamówienie „Na stanie” opłacone i anulowane ze stratą RW (1 szt. * 21,60 zł -> zwrot 21,60 zł, korekta prowizji 108 gr, strata RW 10,00 zł netto)
    app(ChangeCart::class)->handle($buyer, $offer->id, 1);
    $cancelledOrder = app(SubmitCart::class)->handle($buyer, 'cf-cart-002', '+48 600 100 200', livingNoticeAccepted: true)[0];
    $intent2 = app(CreatePaymentIntent::class)->handle($buyer, [$cancelledOrder], 'cf-intent-002');
    $payload2 = json_encode([
        'event_id' => 'evt-paid-002',
        'provider_tx_id' => $intent2->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => 'succeeded',
        'amount_grosze' => $cancelledOrder->total_grosze,
        'currency' => 'PLN',
        'occurred_at' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR);
    app(HandlePaymentWebhook::class)->handle('fake', $payload2, [FakePaymentGateway::SIGNATURE_HEADER => $gateway->signWebhook($payload2)]);

    $cancelResult = app(CancelInStockOrder::class)->handle($owner, $cancelledOrder->refresh(), new CancelInStockOrderData(
        reason: InStockCancelReason::LivestockMortalityOrIllness,
        lossQuantities: [$cancelledOrder->items()->sole()->id => 1],
    ));
    expect($cancelResult->refund)->not->toBeNull();
    app(ProcessPaymentRefund::class)->handle($cancelResult->refund);

    // 5) Ręczna strata RW z sali sprzedaży (1 szt. = 10,00 zł netto) — idempotentnie
    $lossSellable = app(RecordStockLoss::class)->handle($owner, $item->refresh(), new RecordStockLossData(
        sourcePool: StockLossPool::Sellable,
        qty: 1,
        reason: StockLossReason::MortalityTank,
        idempotencyKey: 'cf-loss-sellable-001',
    ));
    app(RecordStockLoss::class)->handle($owner, $item->refresh(), new RecordStockLossData(
        sourcePool: StockLossPool::Sellable,
        qty: 1,
        reason: StockLossReason::MortalityTank,
        idempotencyKey: 'cf-loss-sellable-001',
    ));
    app(CashflowRecorder::class)->recordStockLoss($lossSellable);

    // 6) Ręczny koszt stały (prąd: 123,00 zł brutto / 100,00 zł netto / 23,00 zł VAT 23%) z idempotencją
    $electricityData = new RecordCashflowEntryData(
        direction: CashflowDirection::Expense,
        category: CashflowCategory::Electricity,
        amountGrossGrosze: 12300,
        description: 'Faktura za prąd 06/2026',
        vatRate: VatRate::Rate23,
        locationId: $location->id,
        occurredOn: Carbon::parse('2026-06-10'),
        dueOn: Carbon::parse('2026-06-20'),
        paidAt: null,
        idempotencyKey: 'cf-manual-el-001',
    );
    $elEntry = app(RecordCashflowEntry::class)->handle($owner, $shop, $electricityData);
    $elRepeat = app(RecordCashflowEntry::class)->handle($owner, $shop, $electricityData);
    expect($elRepeat->id)->toBe($elEntry->id);

    // Zestawienie okresu
    $report = app(BuildCashflowReport::class)->handle(
        $owner,
        $shop,
        Carbon::parse('2026-06-01'),
        Carbon::parse('2026-06-30'),
    );

    // Sprzedaż netto: 3 szt. z lady (60,00 zł) + 2 szt. z zamówienia online (40,00 zł) = 100,00 zł (10000 gr)
    // (1 szt. ze storna i 1 szt. ze zwrotu zostały w pełni skorygowane!)
    // COGS: 3 * 1000 + 2 * 1000 = 5000 gr -> Marża handlowa: 5000 gr (50,0%)
    // Straty RW: 2 * 1000 = 2000 gr (1 z anulowania zamówienia + 1 z sali sprzedaży)
    // Prowizja efektywna: 216 + 108 - 108 = 216 gr
    // Koszt stały (prąd netto): 10000 gr
    // Wynik operacyjny: 5000 - 2000 - 216 - 10000 = -7216 gr
    expect($report->netSalesNetGrosze)->toBe(10000)
        ->and($report->netSalesGrossGrosze)->toBe(10800)
        ->and($report->salesVatByRate['8']['vat_grosze'])->toBe(800)
        ->and($report->cogsNetGrosze)->toBe(5000)
        ->and($report->grossMarginGrosze)->toBe(5000)
        ->and($report->grossMarginPercent)->toBe(50.0)
        ->and($report->stockLossesNetGrosze)->toBe(2000)
        ->and($report->platformCommissionGrossGrosze)->toBe(216)
        ->and($report->fixedCostsGrossGrosze)->toBe(12300)
        ->and($report->fixedCostsEffectiveGrosze)->toBe(10000)
        ->and($report->operatingResultGrosze)->toBe(-7216)
        ->and($report->unpaidExpenseGrossGrosze)->toBe(12300)
        ->and($report->stockPurchasePaidGrossGrosze)->toBe(10800)
        ->and($report->stockPurchaseUnpaidGrossGrosze)->toBe(0);

    // Oznaczenie kosztu stałego jako opłaconego i próba usunięcia wpisu automatycznego (zablokowana) vs ręcznego
    app(MarkCashflowPaid::class)->handle($owner, $elEntry);
    expect($elEntry->refresh()->isPaid())->toBeTrue();

    expect(fn () => app(DeleteCashflowEntry::class)->handle($owner, $deliveryEntry))
        ->toThrow(ValidationException::class);

    app(DeleteCashflowEntry::class)->handle($owner, $elEntry);
    expect(CashflowEntry::find($elEntry->id))->toBeNull();

    // Raport dobowy zawiera dane ze sprzedaży z lady, strat RW oraz przepływów
    Carbon::setTestNow('2026-06-11 11:00:00');
    expect(app(BuildDailyReports::class)->handle())->toBe(1);

    $daily = DailyReport::where('shop_id', $shop->id)->sole();
    expect($daily->data['counter_sales']['count'])->toBe(1)
        ->and($daily->data['counter_sales']['voided_count'])->toBe(1)
        ->and($daily->data['counter_sales']['gross_grosze'])->toBe(6480)
        ->and($daily->data['stock_losses']['qty'])->toBe(2)
        ->and($daily->data['stock_losses']['cost_net_grosze'])->toBe(2000)
        ->and($daily->data['cashflow']['income_gross_grosze'])->toBeGreaterThan(0);

    Notification::assertSentTo($owner, DailyReportNotice::class);
});

it('enforces tenant isolation and backoffice permissions on cashflow actions, contract and exports', function () {
    [$shopA, $ownerA, $locationA] = openShop('5260250274', 'Sklep A');
    [$shopB, $ownerB] = openShop('7740001454', 'Sklep B');

    // Bez akceptacji DPA zapis jest zablokowany, a odczyt dozwolony
    expect(fn () => app(RecordCashflowEntry::class)->handle($ownerA, $shopA, new RecordCashflowEntryData(
        direction: CashflowDirection::Expense,
        category: CashflowCategory::Rent,
        amountGrossGrosze: 10000,
        description: 'Czynsz',
    )))->toThrow(AuthorizationException::class);

    app(AcceptShopDpa::class)->handle($ownerA, $shopA);

    $entryA = app(RecordCashflowEntry::class)->handle($ownerA, $shopA, new RecordCashflowEntryData(
        direction: CashflowDirection::Expense,
        category: CashflowCategory::Rent,
        amountGrossGrosze: 10000,
        description: 'Czynsz Sklep A',
        locationId: $locationA->id,
        paidAt: null,
    ));

    // Obcy sklep otrzymuje AuthorizationException w akcjach i kontrakcie oraz 403 na trasach eksportu
    expect(fn () => app(RecordCashflowEntry::class)->handle($ownerB, $shopA, new RecordCashflowEntryData(
        direction: CashflowDirection::Expense,
        category: CashflowCategory::Rent,
        amountGrossGrosze: 5000,
        description: 'Obcy wpis',
    )))->toThrow(AuthorizationException::class);

    expect(fn () => app(MarkCashflowPaid::class)->handle($ownerB, $entryA))->toThrow(AuthorizationException::class);
    expect(fn () => app(DeleteCashflowEntry::class)->handle($ownerB, $entryA))->toThrow(AuthorizationException::class);
    expect(fn () => app(BuildCashflowReport::class)->handle($ownerB, $shopA, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30')))
        ->toThrow(AuthorizationException::class);
    expect(fn () => app(ShopStock::class)->cashflowEntriesForShop($ownerB, $shopA->id, '2026-06-01', '2026-06-30'))
        ->toThrow(AuthorizationException::class);

    $csvUrl = route('shop.backoffice.cashflow-csv', ['shop' => $shopA, 'from' => '2026-06-01', 'to' => '2026-06-30']);
    $printUrl = route('shop.backoffice.cashflow-print', ['shop' => $shopA, 'from' => '2026-06-01', 'to' => '2026-06-30']);

    $this->actingAs($ownerB)->get($csvUrl)->assertForbidden();
    $this->actingAs($ownerB)->get($printUrl)->assertForbidden();

    $this->actingAs($ownerA)->get($csvUrl)
        ->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8')
        ->assertSee('Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.')
        ->assertSee('100,00');

    $this->actingAs($ownerA)->get($printUrl)
        ->assertOk()
        ->assertSee('Zestawienie operacyjne — nie stanowi księgi podatkowej ani KPiR.')
        ->assertSee('Czynsz Sklep A');

    // Po wygaśnięciu okna odczytu właściciel A traci dostęp nawet do odczytu i eksportu
    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
        'trial_days' => 5,
        'grace_days' => 2,
        'export_only_days' => 2,
    ]);
    Carbon::setTestNow('2026-06-30 12:00:00');

    expect(fn () => app(BuildCashflowReport::class)->handle($ownerA, $shopA, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-30')))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($ownerA)->get($csvUrl)->assertForbidden();
});
