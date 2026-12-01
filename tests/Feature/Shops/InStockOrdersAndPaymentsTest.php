<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\CancelInStockOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\EvaluateShopInStockStanding;
use App\Domain\Shops\Actions\ExpireOverdueOrders;
use App\Domain\Shops\Actions\HandlePaymentWebhook;
use App\Domain\Shops\Actions\ProposeOrderAdjustment;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\ReceiveDelivery;
use App\Domain\Shops\Actions\RejectOrder;
use App\Domain\Shops\Actions\RestoreShopInStockStanding;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\ShopInStockStanding;
use App\Domain\Shops\Data\CancelInStockOrderData;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\InStockEligibility;
use App\Domain\Shops\Models\FulfilmentMode;
use App\Domain\Shops\Models\InStockCancelReason;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockLoss;
use App\Domain\Shops\Models\StockLossPool;
use App\Domain\Shops\Models\StockMovement;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\Models\VatRate;
use App\Domain\Shops\Models\WebhookEvent;
use App\Domain\Shops\Notifications\InStockSuspendedNotice;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Filament\Resources\Shops\Pages\ListShops as AdminListShops;
use App\Filament\Shop\Resources\Orders\Pages\ListOrders as ShopListOrders;
use App\Filament\Shop\Widgets\InStockStandingWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    Http::preventStrayRequests();
    Carbon::setTestNow('2026-06-01 12:00:00');
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);
    app(FakePaymentGateway::class)->reset();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Tworzy aktywny sklep z zaakceptowaną umową DPA, zweryfikowanym subkontem płatności online
 * oraz ofertą spiętą z kartoteką magazynową `StockItem`.
 *
 * @return array{0: Shop, 1: User, 2: Location, 3: Offer, 4: StockItem}
 */
function inStockBackofficeSetup(
    string $nip = '5260250274',
    string $name = 'Sklep Na Stanie',
    int $qty = 10,
    int $priceGrosze = 2500,
    Area $area = Area::Fauna,
    ?string $legacyId = null,
): array {
    [$shop, $owner, $location] = openShop($nip, $name);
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

    $id = $legacyId ?? app(Catalog::class)->snapshot($area)[0]->id;
    $offer = app(PublishOffer::class)->handle(
        $owner,
        app(SaveOffer::class)->handle(
            $owner,
            $shop,
            new OfferData($location->id, $area, $id, '', $priceGrosze, now()->subHour(), now()->addDays(30), $qty),
        ),
    );

    $stockItem = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Pozycja magazynowa '.$id,
        area: $area,
        legacyId: $id,
        vatRate: $area === Area::Equipment ? VatRate::Rate23 : VatRate::Rate8,
        retailPriceGrosze: $priceGrosze,
        lastCostNetGrosze: 900,
        lastCostGrossGrosze: 972,
        sellableQty: $qty,
        quarantineQty: 0,
        linkOfferId: $offer->id,
    ));

    return [$shop->refresh(), $owner, $location, $offer->refresh(), $stockItem->refresh()];
}

function sendSignedPaymentWebhook(
    string $eventId,
    PaymentIntent $intent,
    string $status = 'succeeded',
    ?int $amountGrosze = null,
    string $currency = 'PLN',
    ?array $extra = null,
): WebhookEvent {
    $payload = array_merge([
        'event_id' => $eventId,
        'provider_tx_id' => (string) $intent->provider_tx_id,
        'event_type' => "payment.{$status}",
        'status' => $status,
        'amount_grosze' => $amountGrosze ?? $intent->amount_grosze,
        'currency' => $currency,
        'occurred_at' => now()->toIso8601String(),
    ], $extra ?? []);

    $raw = json_encode($payload, JSON_THROW_ON_ERROR);
    $signature = app(FakePaymentGateway::class)->signWebhook($raw);

    return app(HandlePaymentWebhook::class)->handle('fake', $raw, [
        FakePaymentGateway::SIGNATURE_HEADER => $signature,
    ]);
}

function createPaidInStockOrder(User $buyer, Offer $offer, int $qty, string $key): array
{
    app(ChangeCart::class)->handle($buyer, $offer->id, $qty);
    $orders = app(SubmitCart::class)->handle($buyer, $key, '+48 600 100 200', livingNoticeAccepted: true);
    $order = $orders[0];
    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], "pay-{$key}");
    sendSignedPaymentWebhook("evt-{$key}", $intent, 'succeeded');

    return [$order->refresh(), $intent->refresh()];
}

it('immediately reserves stock for in-stock orders, creates a payment intent and releases reservation once on payment_due_at expiry without shop penalty', function () {
    Notification::fake();
    [$shop, $owner, , $offer, $stockItem] = inStockBackofficeSetup(qty: 10, priceGrosze: 2500);
    $buyer = aquarist();

    app(ChangeCart::class)->handle($buyer, $offer->id, 3);
    $orders = app(SubmitCart::class)->handle($buyer, 'instock-key-0001', '+48 600 100 200', livingNoticeAccepted: true);
    $order = $orders[0];

    expect($order->fulfilment_mode)->toBe(FulfilmentMode::InStock)
        ->and($order->payment_mode)->toBe(PaymentMode::Online)
        ->and($order->state)->toBe(OrderState::Confirmed)
        ->and($order->ean13)->toMatch('/^2\d{12}$/')
        ->and($order->decision_due_at)->toBeNull()
        ->and($order->payment_due_at?->toDateTimeString())->toBe('2026-06-01 12:15:00')
        ->and($order->items()->sole()->qty_confirmed)->toBe(3)
        ->and($stockItem->refresh()->sellable_qty)->toBe(7)
        ->and($stockItem->reserved_qty)->toBe(3)
        ->and($offer->refresh()->free_qty)->toBe(7)
        ->and($offer->reserved_qty)->toBe(3)
        ->and(Reservation::where('offer_id', $offer->id)->sole()->state)->toBe('held')
        ->and(StockMovement::where('stock_item_id', $stockItem->id)->where('kind', 'reserve')->count())->toBe(1);

    // W stanie Confirmed (przed wpłatą) sklep NIE dostaje jeszcze powiadomienia do kompletacji.
    Notification::assertNotSentTo($owner, OrderNotice::class);

    // Ponowienie wysyłki koszyka tym samym kluczem jest idempotentne i nie rezerwuje ponownie.
    $replayed = app(SubmitCart::class)->handle($buyer, 'instock-key-0001', '+48 600 100 200', livingNoticeAccepted: true);
    expect($replayed[0]->id)->toBe($order->id)
        ->and($stockItem->refresh()->sellable_qty)->toBe(7)
        ->and($stockItem->reserved_qty)->toBe(3);

    // Intencja płatności z podziałem w groszach (idempotentna).
    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'pay-instock-0001');
    $intentRepeat = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'pay-instock-0001');
    expect($intent->id)->toBe($intentRepeat->id)
        ->and($intent->amount_grosze)->toBe(7500)
        ->and($intent->status)->toBe(PaymentIntent::STATUS_PENDING)
        ->and($intent->allocations()->sole()->net_shop_grosze)->toBe(7500);

    // Po upływie checkout_payment_minutes (15 min) wygaszanie zwalnia rezerwację dokładnie raz i nie obciąża wskaźnika sklepu.
    Carbon::setTestNow('2026-06-01 12:16:00');
    expect(app(ExpireOverdueOrders::class)->handle())->toBe(1)
        ->and(app(ExpireOverdueOrders::class)->handle())->toBe(0);

    $order->refresh();
    $stockItem->refresh();
    $offer->refresh();

    expect($order->state)->toBe(OrderState::Closed)
        ->and($order->cancelled_by_shop)->toBeFalse()
        ->and($stockItem->sellable_qty)->toBe(10)
        ->and($stockItem->reserved_qty)->toBe(0)
        ->and($offer->free_qty)->toBe(10)
        ->and($offer->reserved_qty)->toBe(0)
        ->and(Reservation::where('offer_id', $offer->id)->sole()->state)->toBe('released')
        ->and($intent->refresh()->status)->toBe(PaymentIntent::STATUS_EXPIRED);

    $standing = app(EvaluateShopInStockStanding::class)->inspect($shop);
    expect($standing->paidInStockCount)->toBe(0)
        ->and($standing->cancelledInStockCount)->toBe(0)
        ->and($standing->suspended)->toBeFalse();
});

it('processes signed payment webhooks idempotently, verifies pickup codes and auto-refunds late payments after expiry', function () {
    Notification::fake();
    [$shop, $owner, , $offer, $stockItem] = inStockBackofficeSetup(qty: 10, priceGrosze: 2000);
    $buyer = aquarist();

    app(ChangeCart::class)->handle($buyer, $offer->id, 2);
    $order = app(SubmitCart::class)->handle($buyer, 'webhook-key-0001', '+48 600 100 200', livingNoticeAccepted: true)[0];
    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'pay-webhook-0001');

    // Błędny podpis HTTP → 401
    $badRaw = json_encode([
        'event_id' => 'evt-bad-sig',
        'provider_tx_id' => $intent->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => 'succeeded',
        'amount_grosze' => 4000,
        'currency' => 'PLN',
    ], JSON_THROW_ON_ERROR);
    $this->call('POST', '/webhooki/platnosci/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_FAKE_SIGNATURE' => 'invalid-signature',
    ], $badRaw)->assertUnauthorized();
    expect($order->refresh()->state)->toBe(OrderState::Confirmed);

    // Niezgodna kwota w webhooku → odrzucona (webhook failed, zamówienie nadal Confirmed)
    $mismatchEvent = sendSignedPaymentWebhook('evt-mismatch-1', $intent, 'succeeded', amountGrosze: 3999);
    expect($mismatchEvent->status)->toBe(WebhookEvent::STATUS_FAILED)
        ->and($order->refresh()->state)->toBe(OrderState::Confirmed);

    // Poprawny webhook przez trasę HTTP + idempotentna powtórka
    $goodRaw = json_encode([
        'event_id' => 'evt-ok-1',
        'provider_tx_id' => $intent->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => 'succeeded',
        'amount_grosze' => 4000,
        'currency' => 'PLN',
        'buyer_email' => $buyer->email,
    ], JSON_THROW_ON_ERROR);
    $goodSig = app(FakePaymentGateway::class)->signWebhook($goodRaw);

    $this->call('POST', '/webhooki/platnosci/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_FAKE_SIGNATURE' => $goodSig,
    ], $goodRaw)->assertOk()->assertJson(['status' => WebhookEvent::STATUS_PROCESSED]);

    $this->call('POST', '/webhooki/platnosci/fake', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_FAKE_SIGNATURE' => $goodSig,
    ], $goodRaw)->assertOk();

    expect($order->refresh()->state)->toBe(OrderState::Paid)
        ->and($order->paid_grosze)->toBe(4000)
        ->and($order->paid_at)->not->toBeNull()
        ->and(WebhookEvent::where('event_id', 'evt-ok-1')->count())->toBe(1);

    Notification::assertSentToTimes($owner, OrderNotice::class, 1);
    Notification::assertSentTo($owner, OrderNotice::class, fn (OrderNotice $n) => $n->kind === 'paid_in_stock');
    Notification::assertSentTo($buyer, OrderNotice::class, fn (OrderNotice $n) => $n->kind === 'paid');

    // Dla opłaconego zamówienia „Na stanie” blokujemy RejectOrder, ProposeOrderAdjustment, ręczne Paid i zwykłe CloseOrder
    expect(fn () => app(RejectOrder::class)->handle($owner, $order, 'brak_aktualnej_oferty'))->toThrow(ValidationException::class)
        ->and(fn () => app(ProposeOrderAdjustment::class)->handle($owner, $order, [$order->items()->sole()->id => 1], 'brak'))->toThrow(ValidationException::class)
        ->and(fn () => app(CloseOrder::class)->handle($owner, $order, 'chcę zamknąć', 'zwrot'))->toThrow(ValidationException::class);

    // Przejście do Ready generuje 6-cyfrowy kod odbioru; PickedUp wymaga kodu i blokuje po błędach
    app(AdvanceOrder::class)->handle($owner, $order, OrderState::Preparing);
    $ready = app(AdvanceOrder::class)->handle($owner, $order, OrderState::Ready);
    $pickupCode = (string) $ready->pickup_code_encrypted;
    expect($pickupCode)->toMatch('/^\d{6}$/')
        ->and($ready->pickup_due_at)->not->toBeNull();

    expect(fn () => app(AdvanceOrder::class)->handle($owner, $ready, OrderState::PickedUp, $pickupCode === '000000' ? '999999' : '000000'))
        ->toThrow(ValidationException::class);
    expect($ready->refresh()->pickup_code_attempts)->toBe(1);

    $picked = app(AdvanceOrder::class)->handle($owner, $ready, OrderState::PickedUp, $pickupCode);
    expect($picked->state)->toBe(OrderState::PickedUp)
        ->and($stockItem->refresh()->sellable_qty)->toBe(8)
        ->and($stockItem->reserved_qty)->toBe(0);

    // Wyścig: spóźniony webhook po wygaśnięciu zamówienia „Na stanie” nie przywraca rezerwacji i zleca zwrot 100%
    app(ChangeCart::class)->handle($buyer, $offer->id, 2);
    $expiredOrder = app(SubmitCart::class)->handle($buyer, 'late-key-0002', '+48 600 100 200', livingNoticeAccepted: true)[0];
    $lateIntent = app(CreatePaymentIntent::class)->handle($buyer, [$expiredOrder], 'pay-late-0002');

    Carbon::setTestNow(now()->addMinutes(20));
    expect(app(ExpireOverdueOrders::class)->handle())->toBe(1);
    expect($expiredOrder->refresh()->state)->toBe(OrderState::Closed)
        ->and($stockItem->refresh()->sellable_qty)->toBe(8)
        ->and($stockItem->reserved_qty)->toBe(0);

    sendSignedPaymentWebhook('evt-late-ok', $lateIntent, 'succeeded');

    $expiredOrder->refresh();
    $lateRefund = PaymentRefund::where('order_id', $expiredOrder->id)->sole();
    expect($expiredOrder->state)->toBe(OrderState::Closed)
        ->and($expiredOrder->refunded_grosze)->toBe(4000)
        ->and($stockItem->refresh()->sellable_qty)->toBe(8)
        ->and($stockItem->reserved_qty)->toBe(0)
        ->and($lateRefund->reason_code)->toBe('late_payment_after_expiry')
        ->and($lateRefund->status)->toBe(PaymentRefund::STATUS_SUCCEEDED);
    Notification::assertSentTo($buyer, OrderNotice::class, fn (OrderNotice $n) => $n->kind === 'late_payment_refunded');
});

it('cancels paid in-stock orders with livestock mortality loss without returning dead stock and zeros integration stock', function () {
    Notification::fake();
    [$shop, $owner, $location, $offer, $stockItem] = inStockBackofficeSetup(qty: 0, priceGrosze: 3000, area: Area::Fauna);

    // Przyjmujemy dostawę 10 sztuk po cenie zakupu 800 gr netto (partia pod wycenę straty RW)
    app(ReceiveDelivery::class)->handle($owner, $shop, new DeliveryData(
        locationId: $location->id,
        docNumber: 'PZ/2026/001',
        issuedOn: Carbon::parse('2026-06-01'),
        lines: [
            new DeliveryLineData(
                stockItemId: $stockItem->id,
                qty: 10,
                unitCostNetGrosze: 800,
                vatRate: VatRate::Rate8,
                toQuarantine: false,
            ),
        ],
        idempotencyKey: 'deliv-instock-001',
    ));

    $stockItem->refresh();
    $offer->refresh();
    $batch = StockBatch::where('stock_item_id', $stockItem->id)->sole();
    expect($stockItem->sellable_qty)->toBe(10)
        ->and($offer->free_qty)->toBe(10)
        ->and($batch->remaining_sellable_qty)->toBe(10);

    $buyer = aquarist();
    [$order] = createPaidInStockOrder($buyer, $offer, 4, 'loss-ord-001');
    $orderItem = $order->items()->sole();

    expect($stockItem->refresh()->sellable_qty)->toBe(6)
        ->and($stockItem->reserved_qty)->toBe(4);

    // 3 sztuki padły przed wydaniem, 1 sztuka jest zdrowa i wraca do sprzedaży
    $result = app(CancelInStockOrder::class)->handle($owner, $order, new CancelInStockOrderData(
        reason: InStockCancelReason::LivestockMortalityOrIllness,
        note: 'Objawy choroby w zbiorniku sprzedażowym przed odłowem',
        disposalNote: 'Utylizacja zgodnie z procedurą sklepu',
        lossQuantities: [$orderItem->id => 3],
        idempotencyKey: 'cancel-loss-001',
    ));

    $stockItem->refresh();
    $offer->refresh();
    $batch->refresh();
    $loss = StockLoss::where('order_id', $order->id)->sole();

    expect($result->order->state)->toBe(OrderState::Closed)
        ->and($result->order->cancelled_by_shop)->toBeTrue()
        ->and($result->order->cancel_reason_code)->toBe(InStockCancelReason::LivestockMortalityOrIllness)
        ->and($result->order->refunded_grosze)->toBe(12000)
        ->and($result->refund?->fresh()?->status)->toBe(PaymentRefund::STATUS_SUCCEEDED)
        ->and($result->refund?->amount_grosze)->toBe(12000)
        ->and($loss->source_pool)->toBe(StockLossPool::Reserved)
        ->and($loss->qty)->toBe(3)
        ->and($loss->unit_cost_net_grosze)->toBe(800)
        ->and($loss->total_cost_net_grosze)->toBe(2400)
        ->and($stockItem->sellable_qty)->toBe(7)
        ->and($stockItem->reserved_qty)->toBe(0)
        ->and($offer->free_qty)->toBe(7)
        ->and($offer->reserved_qty)->toBe(0)
        ->and($batch->remaining_sellable_qty)->toBe(7);

    Notification::assertSentTo($buyer, OrderNotice::class, fn (OrderNotice $n) => $n->kind === 'cancelled_by_shop');

    // Ponowne wywołanie jest idempotentne — nie dubluje straty ani zwrotu
    $repeat = app(CancelInStockOrder::class)->handle($owner, $order, new CancelInStockOrderData(
        reason: InStockCancelReason::LivestockMortalityOrIllness,
        lossQuantities: [$orderItem->id => 3],
        idempotencyKey: 'cancel-loss-001',
    ));
    expect($repeat->order->id)->toBe($order->id)
        ->and(StockLoss::where('order_id', $order->id)->count())->toBe(1)
        ->and(PaymentRefund::where('order_id', $order->id)->count())->toBe(1);

    // Dla oferty z integracji API anulowanie z powodem straty/rozjazdu zeruje Offer.free_qty do kolejnego wsadu
    [$apiShop, $apiOwner, $apiLocation] = openShop('7740001454', 'Sklep API');
    MerchantAccount::create([
        'shop_id' => $apiShop->id,
        'provider' => 'fake',
        'external_merchant_id' => "fake_merchant_{$apiShop->id}",
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);
    $faunaId = faunaIds(2)[1];
    $apiOffer = app(PublishOffer::class)->handle(
        $apiOwner,
        app(SaveOffer::class)->handle($apiOwner, $apiShop, new OfferData($apiLocation->id, Area::Fauna, $faunaId, '', 1800, now()->subHour(), now()->addDays(30), 10)),
    );
    $apiOffer->forceFill(['stock_source' => StockSource::Integration, 'stock_synced_at' => now()])->save();

    [$apiOrder] = createPaidInStockOrder($buyer, $apiOffer->refresh(), 2, 'api-cancel-001');
    expect($apiOffer->refresh()->free_qty)->toBe(8)->and($apiOffer->reserved_qty)->toBe(2);

    app(CancelInStockOrder::class)->handle($apiOwner, $apiOrder, new CancelInStockOrderData(
        reason: InStockCancelReason::StockDiscrepancy,
        note: 'Brak na półce',
    ));

    expect($apiOffer->refresh()->free_qty)->toBe(0)
        ->and($apiOffer->reserved_qty)->toBe(0)
        ->and($apiOrder->refresh()->refunded_grosze)->toBe(3600);

    // Walidacja: powód śnięcia/choroby niedozwolony dla zamówienia wyłącznie ze sprzętem
    [$eqShop, $eqOwner, , $eqOffer] = inStockBackofficeSetup('5252344078', 'Sklep Sprzęt', qty: 5, priceGrosze: 5000, area: Area::Equipment);
    [$eqOrder] = createPaidInStockOrder($buyer, $eqOffer, 1, 'eq-cancel-001');
    expect(fn () => app(CancelInStockOrder::class)->handle($eqOwner, $eqOrder, new CancelInStockOrderData(
        reason: InStockCancelReason::LivestockMortalityOrIllness,
    )))->toThrow(ValidationException::class);
});

it('suspends shop in-stock status when cancellation threshold is exceeded, sends P2B notice and restores without immediate re-suspension', function () {
    Notification::fake();
    shopSetting(SettingKey::ShopOrders, [
        'daily_orders' => 50,
        'qty_min' => 1,
        'qty_max' => 50,
        'pseudonymize_days' => 90,
        'report_hour' => 10,
    ]);
    shopSetting(SettingKey::ShopInStockPolicy, [
        ...SettingKey::ShopInStockPolicy->default(),
        'cancel_rate_window_days' => 30,
        'cancel_rate_max_bps' => 500,
        'cancel_rate_min_orders' => 10,
    ]);

    [$shop, $owner, , $offer] = inStockBackofficeSetup(qty: 100, priceGrosze: 1500);
    $buyer = aquarist();
    $admin = User::factory()->admin()->create();

    // 9 opłaconych zamówień „Na stanie” — pierwsze anulowanie (1/9 = 11,1%) NIE zawiesza, bo min_orders = 10
    $orders = [];
    for ($i = 1; $i <= 9; $i++) {
        [$orders[$i]] = createPaidInStockOrder($buyer, $offer->refresh(), 1, "stand-ord-{$i}");
    }

    // 10. opłacone zamówienie + anulowanie → 1 z 10 (10,0% > 5,0%, przy min_orders = 10) → automatyczne zawieszenie
    [$order10] = createPaidInStockOrder($buyer, $offer->refresh(), 1, 'stand-ord-10');
    $cancelResult = app(CancelInStockOrder::class)->handle($owner, $order10, new CancelInStockOrderData(
        reason: InStockCancelReason::Other,
        note: 'Awaria zbiornika',
    ));

    $shop->refresh();
    expect($cancelResult->standing->suspended)->toBeTrue()
        ->and($cancelResult->standing->paidInStockCount)->toBe(10)
        ->and($cancelResult->standing->cancelledInStockCount)->toBe(1)
        ->and($cancelResult->standing->rateBps)->toBe(1000)
        ->and($shop->in_stock_suspended_at)->not->toBeNull()
        ->and($shop->in_stock_suspension_reason)->toContain('1 z 10');

    // Oferta natychmiast traci status „Na stanie”, ale pozostaje widoczna jako „Do potwierdzenia”
    expect(app(InStockEligibility::class)->evaluate($offer->refresh())->reason)->toBe('shop_in_stock_suspended');
    $publicList = app(PublicOffers::class)->forRecords($offer->area, [$offer->legacy_id])[$offer->legacy_id];
    expect($publicList)->toHaveCount(1)
        ->and($publicList[0]->inStock)->toBeFalse();

    // Właściciel sklepu dostał powiadomienie P2B z uzasadnieniem
    Notification::assertSentTo($owner, InStockSuspendedNotice::class);

    // Kontrakt ShopInStockStanding zwraca zawieszony sklep
    $suspendedList = app(ShopInStockStanding::class)->suspendedShops();
    expect($suspendedList)->toHaveCount(1)
        ->and($suspendedList[0]->shopId)->toBe($shop->id);

    // Zwykły użytkownik i właściciel nie mogą sami przywrócić statusu
    expect(fn () => app(RestoreShopInStockStanding::class)->handle($owner, $shop, 'proszę'))->toThrow(AuthorizationException::class);

    // Administrator przywraca status z obowiązkowym uzasadnieniem
    $restored = app(RestoreShopInStockStanding::class)->handle($admin, $shop, 'Sklep zaktualizował stany magazynowe po kontroli.');
    expect($restored->in_stock_suspended_at)->toBeNull()
        ->and($restored->in_stock_restored_at)->not->toBeNull()
        ->and(app(InStockEligibility::class)->isEligible($offer->refresh()))->toBeTrue()
        ->and(Activity::where('subject_type', Shop::class)->where('subject_id', $shop->id)->where('description', 'like', '%Przywrócono%')->exists())->toBeTrue();

    // Ponowna ocena bez nowego anulowania NIE zawiesza ponownie sklepu (mimo historycznego 1/10 w oknie 30 dni)
    $afterRestore = app(EvaluateShopInStockStanding::class)->handle($restored);
    expect($afterRestore->suspended)->toBeFalse()
        ->and($afterRestore->cancelledSinceRestoreCount)->toBe(0);

    // Dopiero kolejne NOWE anulowanie po przywróceniu zawiesza sklep ponownie
    Carbon::setTestNow('2026-06-01 12:05:00');
    [$order11] = createPaidInStockOrder($buyer, $offer->refresh(), 1, 'stand-ord-11');
    $secondSuspend = app(CancelInStockOrder::class)->handle($owner, $order11, new CancelInStockOrderData(
        reason: InStockCancelReason::Other,
        note: 'Kolejny brak towaru',
    ));
    expect($secondSuspend->standing->suspended)->toBeTrue()
        ->and($secondSuspend->standing->cancelledInStockCount)->toBe(2)
        ->and($secondSuspend->standing->cancelledSinceRestoreCount)->toBe(1);
});

it('renders cart with default online payment for in-stock offers without dark patterns, handles shop and admin panel actions, and pseudonymizes payment PII', function () {
    Notification::fake();
    [$shopInStock, $ownerInStock, $locA, $inStockOffer] = inStockBackofficeSetup('5260250274', 'Sklep Szybki', qty: 10, priceGrosze: 2500);
    [$shopToConfirm, $ownerToConfirm, $locB] = openShop('7740001454', 'Sklep Zwykły');
    $secondFauna = faunaIds(2)[1];
    $toConfirmOffer = publishedOffer($ownerToConfirm, $shopToConfirm, $locB, $secondFauna, qty: 5);
    $buyer = aquarist();

    // Koszyk wielosklepowy: Sklep A (Na stanie) + Sklep B (Do potwierdzenia)
    app(ChangeCart::class)->handle($buyer, $inStockOffer->id, 2);
    app(ChangeCart::class)->handle($buyer, $toConfirmOffer->id, 1);

    $this->actingAs($buyer)
        ->get('/koszyk')
        ->assertOk()
        ->assertSee('Na stanie — odbiór')
        ->assertSee('Dostępność do potwierdzenia')
        ->assertSee('Płatność online (BLIK, szybki przelew, karta)')
        ->assertSee('Płatność w sklepie przy odbiorze (gotówką lub kartą)')
        ->assertSee('Złóż zamówienia i przejdź do płatności');

    // Wysłanie mieszanego koszyka między dwoma różnymi sklepami tworzy osobne zamówienia i przekierowuje do płatności online
    $response = $this->actingAs($buyer)->post('/koszyk/wyslij', [
        'key' => 'multi-shop-cart-001',
        'phone' => '+48 600 100 200',
        'living_notice' => '1',
        'payment_modes' => [
            $shopInStock->id => 'online',
            $shopToConfirm->id => 'at_pickup',
        ],
    ]);
    $intent = PaymentIntent::sole();
    $response->assertRedirect($intent->redirect_url);

    $inStockOrder = Order::where('shop_id', $shopInStock->id)->sole();
    $toConfirmOrder = Order::where('shop_id', $shopToConfirm->id)->sole();
    expect($inStockOrder->fulfilment_mode)->toBe(FulfilmentMode::InStock)
        ->and($inStockOrder->state)->toBe(OrderState::Confirmed)
        ->and($toConfirmOrder->fulfilment_mode)->toBe(FulfilmentMode::ToConfirm)
        ->and($toConfirmOrder->state)->toBe(OrderState::New);

    // Mieszanie ofert Na stanie i Do potwierdzenia w tym samym sklepie jest odrzucane
    $manualOfferSameShop = publishedOffer($ownerInStock, $shopInStock, $locA, $secondFauna, qty: 5);
    app(ChangeCart::class)->handle($buyer, $inStockOffer->id, 1);
    app(ChangeCart::class)->handle($buyer, $manualOfferSameShop->id, 1);
    expect(fn () => app(SubmitCart::class)->handle($buyer, 'mixed-same-shop-001', '+48 600 100 200', livingNoticeAccepted: true))
        ->toThrow(ValidationException::class);

    // Opłacenie zamówienia Na stanie i widok panelu sklepu (widżet + akcja anulowania z powodem)
    sendSignedPaymentWebhook('evt-ui-paid', $intent, 'succeeded', extra: ['buyer_email' => $buyer->email]);

    inShopPanel($shopInStock, $ownerInStock);
    Livewire::test(InStockStandingWidget::class)
        ->assertSee('Status ofert „Na stanie”')
        ->assertSee('Wskaźnik anulowań');

    $orderItem = $inStockOrder->items()->sole();
    Livewire::test(ShopListOrders::class)
        ->assertTableActionVisible('cancelInStock', $inStockOrder->refresh())
        ->assertTableActionHidden('close', $inStockOrder)
        ->callTableAction('cancelInStock', $inStockOrder, [
            'reason' => InStockCancelReason::LivestockMortalityOrIllness->value,
            "loss_qty_{$orderItem->id}" => 2,
            'note' => 'Śnięcie przed wydaniem',
        ])
        ->assertHasNoTableActionErrors();

    expect($inStockOrder->refresh()->state)->toBe(OrderState::Closed)
        ->and($inStockOrder->cancelled_by_shop)->toBeTrue()
        ->and(StockLoss::where('order_id', $inStockOrder->id)->sole()->qty)->toBe(2);

    // Panel /admin: zakładka zawieszonych sklepów i ręczne przywrócenie statusu
    $shopInStock->forceFill([
        'in_stock_suspended_at' => now(),
        'in_stock_suspension_reason' => 'Przekroczono próg anulowań (test UI).',
    ])->save();

    $admin = User::factory()->admin()->create();
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');

    Livewire::test(AdminListShops::class)
        ->set('activeTab', 'in_stock_suspended')
        ->assertCanSeeTableRecords([$shopInStock])
        ->assertCanNotSeeTableRecords([$shopToConfirm])
        ->callTableAction('restoreInStock', $shopInStock, ['reason' => 'Przegląd zakończony pozytywnie'])
        ->assertHasNoTableActionErrors();

    expect($shopInStock->refresh()->in_stock_suspended_at)->toBeNull()
        ->and($shopInStock->in_stock_restored_at)->not->toBeNull();

    // Pseudonimizacja usuwa dane osobowe z webhooka i odłącza intencję płatności, zachowując kwoty
    Carbon::setTestNow(now()->addDays(95));
    app(PseudonymizeOrders::class)->handle();
    expect($intent->refresh()->user_id)->toBeNull()
        ->and(WebhookEvent::where('event_id', 'evt-ui-paid')->sole()->payload)->not->toHaveKey('buyer_email')
        ->and($inStockOrder->refresh()->total_grosze)->toBe(5000);
});

it('respects auto_expire_paid_ready when expiring overdue ready orders and refunds paid online orders once', function () {
    Notification::fake();
    [$shopInStock, $ownerInStock, , $inStockOffer, $stockItem] = inStockBackofficeSetup('5260250274', 'Sklep Odbiór Online', qty: 10, priceGrosze: 2500);
    [$shopPickup, $ownerPickup, $locPickup] = openShop('7740001454', 'Sklep Odbiór Lada');
    $pickupOffer = publishedOffer($ownerPickup, $shopPickup, $locPickup, faunaIds(2)[1], qty: 5);
    $buyer = aquarist();

    // 1. Opłacone zamówienie „Na stanie” w stanie Ready
    [$paidOrder] = createPaidInStockOrder($buyer, $inStockOffer, 2, 'ready-paid-001');
    app(AdvanceOrder::class)->handle($ownerInStock, $paidOrder, OrderState::Ready);

    // 2. Zamówienie płatne przy odbiorze w stanie Ready
    app(ChangeCart::class)->handle($buyer, $pickupOffer->id, 1);
    $pickupOrder = app(SubmitCart::class)->handle($buyer, 'ready-pickup-001', '+48 600 100 200', livingNoticeAccepted: true)[0];
    app(ApproveOrder::class)->handle($ownerPickup, $pickupOrder);
    app(AdvanceOrder::class)->handle($ownerPickup, $pickupOrder, OrderState::Ready);

    expect($paidOrder->refresh()->state)->toBe(OrderState::Ready)
        ->and($paidOrder->pickup_due_at)->not->toBeNull()
        ->and($pickupOrder->refresh()->state)->toBe(OrderState::Ready)
        ->and($pickupOrder->pickup_due_at)->not->toBeNull()
        ->and($stockItem->refresh()->sellable_qty)->toBe(8)
        ->and($stockItem->reserved_qty)->toBe(2)
        ->and($pickupOffer->refresh()->free_qty)->toBe(4)
        ->and($pickupOffer->reserved_qty)->toBe(1);

    // Po upływie terminu odbioru (domyślnie auto_expire_paid_ready = false) wygasa wyłącznie zamówienie przy odbiorze
    Carbon::setTestNow(now()->addHours(49));
    expect(app(ExpireOverdueOrders::class)->handle())->toBe(1);

    expect($pickupOrder->refresh()->state)->toBe(OrderState::Closed)
        ->and($pickupOrder->cancelled_by_shop)->toBeFalse()
        ->and($pickupOffer->refresh()->free_qty)->toBe(5)
        ->and($pickupOffer->reserved_qty)->toBe(0)
        ->and($paidOrder->refresh()->state)->toBe(OrderState::Ready)
        ->and($stockItem->refresh()->sellable_qty)->toBe(8)
        ->and($stockItem->reserved_qty)->toBe(2)
        ->and(PaymentRefund::where('order_id', $paidOrder->id)->exists())->toBeFalse();

    // Po włączeniu auto_expire_paid_ready = true opłacone zamówienie wygasa ze zwolnieniem rezerwacji i zwrotem 100% bez kary sklepu
    shopSetting(SettingKey::ShopInStockPolicy, [
        ...SettingKey::ShopInStockPolicy->default(),
        'auto_expire_paid_ready' => true,
    ]);

    expect(app(ExpireOverdueOrders::class)->handle())->toBe(1)
        ->and(app(ExpireOverdueOrders::class)->handle())->toBe(0);

    $paidOrder->refresh();
    $stockItem->refresh();
    $inStockOffer->refresh();
    $refund = PaymentRefund::where('order_id', $paidOrder->id)->sole();

    expect($paidOrder->state)->toBe(OrderState::Closed)
        ->and($paidOrder->cancelled_by_shop)->toBeFalse()
        ->and($paidOrder->refunded_grosze)->toBe(5000)
        ->and($stockItem->sellable_qty)->toBe(10)
        ->and($stockItem->reserved_qty)->toBe(0)
        ->and($inStockOffer->free_qty)->toBe(10)
        ->and($inStockOffer->reserved_qty)->toBe(0)
        ->and(Reservation::where('offer_id', $inStockOffer->id)->sole()->state)->toBe('released')
        ->and($refund->reason_code)->toBe('pickup_expired')
        ->and($refund->amount_grosze)->toBe(5000)
        ->and($refund->status)->toBe(PaymentRefund::STATUS_SUCCEEDED);

    $standing = app(EvaluateShopInStockStanding::class)->inspect($shopInStock);
    expect($standing->paidInStockCount)->toBe(1)
        ->and($standing->cancelledInStockCount)->toBe(0)
        ->and($standing->suspended)->toBeFalse();

    Notification::assertSentTo($buyer, OrderNotice::class, fn (OrderNotice $n) => $n->kind === 'expired' && $n->order->id === $paidOrder->id);
});
