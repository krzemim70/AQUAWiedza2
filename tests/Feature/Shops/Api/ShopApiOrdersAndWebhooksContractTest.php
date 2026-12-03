<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Actions\HandlePaymentWebhook;
use App\Domain\Shops\Actions\SaveShopWebhookEndpoint;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Data\OrderInvoiceData;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\Jobs\DeliverShopWebhookJob;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentIntent;
use App\Domain\Shops\Models\PaymentRefund;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\ShopWebhookDelivery;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopWebhookEvent;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\Notifications\WebhookEndpointDisabledNotice;
use App\Domain\Shops\Webhooks\WebhookDnsResolver;
use App\Domain\Shops\Webhooks\WebhookSigner;
use App\Domain\Shops\Webhooks\WebhookUrlValidator;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);

    // Deterministyczny resolver DNS w testach: domeny testowe rozwiązują się na publiczne IP, a *.internal-test.pl na prywatne.
    $this->app->bind(WebhookDnsResolver::class, static fn (): WebhookDnsResolver => new class implements WebhookDnsResolver
    {
        public function resolve(string $host): array
        {
            if (str_contains($host, 'private-dns')) {
                return ['192.168.10.25'];
            }

            return ['93.184.216.34'];
        }
    });
});

afterEach(fn () => Carbon::setTestNow());

it('withholds unpaid in-stock orders from API/webhooks, sends HMAC webhook after payment without PII, and enforces pickup_code lock', function (): void {
    Carbon::setTestNow('2026-12-01 12:00:00');
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);

    [$shop, $owner, $loc] = openShop();
    $offer = publishedOffer($owner, $shop, $loc, faunaIds(1)[0], qty: 6);
    $offer->forceFill([
        'external_sku' => 'FAUNA-001',
        'stock_source' => StockSource::Integration,
        'stock_synced_at' => now(),
    ])->save();

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_ord_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'ERP', ShopApiAbility::values());

    $capturedWebhookRequests = [];
    Http::fake([
        'https://erp.sklep-przyklad.pl/*' => function (HttpClientRequest $request) use (&$capturedWebhookRequests) {
            $capturedWebhookRequests[] = $request;

            return Http::response(['ok' => true], 200);
        },
    ]);

    // Konfiguracja endpointu webhooków przez API
    $endpointRes = $this->withToken($token->plainTextToken)
        ->putJson('/api/v1/shop/webhooks/endpoint', [
            'url' => 'https://erp.sklep-przyklad.pl/webhooks/aikwarium',
            'events' => [
                ShopWebhookEvent::OrderCreated->value,
                ShopWebhookEvent::OrderStateChanged->value,
                ShopWebhookEvent::InStockStatusChanged->value,
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.active', true);

    $signingSecret = (string) $endpointRes->json('data.signing_secret');
    expect($signingSecret)->toStartWith('whsec_');

    // Klient składa zamówienie „Na stanie” z danymi faktury VAT (jeszcze nieopłacone -> Confirmed)
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 2, add: true);
    $orders = app(SubmitCart::class)->handle(
        user: $buyer,
        idempotencyKey: 'checkout-in-stock-001',
        phone: '+48 600 100 200',
        invoice: new OrderInvoiceData('5252674798', 'Akwarystyka Sp. z o.o.', 'ul. Wodna 5, Warszawa'),
        livingNoticeAccepted: true,
    );
    $order = $orders[0];

    // Przed opłaceniem: brak webhooka order.created, brak na domyślnej liście i brak PII przy diagnostycznym odczycie
    expect($capturedWebhookRequests)->toHaveCount(0);

    $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/shop/orders')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->withToken($token->plainTextToken)
        ->getJson("/api/v1/shop/orders/{$order->public_id}")
        ->assertOk()
        ->assertJsonPath('data.contact', null)
        ->assertJsonPath('data.invoice', null)
        ->assertJsonPath('data.requires_nip_on_receipt', false);

    // Płatność online: CreatePaymentIntent + webhook operatora płatności (Confirmed -> Paid)
    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'pay-intent-api-001');
    $gateway = app(FakePaymentGateway::class);
    $paymentWebhookBody = json_encode([
        'event_id' => 'evt-paid-001',
        'provider_tx_id' => $intent->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => PaymentIntent::STATUS_SUCCEEDED,
        'amount_grosze' => $intent->amount_grosze,
        'currency' => 'PLN',
        'occurred_at' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR);

    app(HandlePaymentWebhook::class)->handle('fake', $paymentWebhookBody, [
        FakePaymentGateway::SIGNATURE_HEADER => $gateway->signWebhook($paymentWebhookBody),
    ]);

    // Webhook order.created (i order.state_changed) został wysłany z poprawnym podpisem HMAC i bez danych osobowych
    $orderCreatedReq = collect($capturedWebhookRequests)->first(
        static fn (HttpClientRequest $r): bool => $r->header('X-Aikwarium-Event')[0] === ShopWebhookEvent::OrderCreated->value,
    );
    expect($orderCreatedReq)->not->toBeNull();

    $rawBody = $orderCreatedReq->body();
    $timestamp = (int) $orderCreatedReq->header('X-Aikwarium-Timestamp')[0];
    $signatureHeader = (string) $orderCreatedReq->header('X-Aikwarium-Signature')[0];

    expect(WebhookSigner::verify($signatureHeader, $rawBody, $signingSecret, 300, $timestamp))->toBeTrue()
        ->and($signatureHeader)->toContain('v1='.hash_hmac('sha256', "{$timestamp}.{$rawBody}", $signingSecret))
        ->and($rawBody)->not->toContain($buyer->email)
        ->and($rawBody)->not->toContain('+48 600 100 200')
        ->and($rawBody)->not->toContain('5252674798')
        ->and($rawBody)->not->toContain('pickup_code');

    // Po opłaceniu GET /orders/{publicId} udostępnia kontakt i fakturę VAT (NIP), ale nigdy pickup_code
    $orderDetail = $this->withToken($token->plainTextToken)
        ->getJson("/api/v1/shop/orders/{$order->public_id}")
        ->assertOk()
        ->assertJsonPath('data.state', OrderState::Paid->value)
        ->assertJsonPath('data.contact.email', $buyer->email)
        ->assertJsonPath('data.invoice.buyer_nip', '5252674798')
        ->assertJsonPath('data.requires_nip_on_receipt', true)
        ->assertJsonPath('data.items.0.external_sku', 'FAUNA-001');

    expect(array_key_exists('pickup_code', $orderDetail->json('data')))->toBeFalse();

    // Przejście prepare -> ready
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ord-prepare-001')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/prepare")
        ->assertOk()
        ->assertJsonPath('data.state', 'preparing');

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ord-ready-001')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/ready")
        ->assertOk()
        ->assertJsonPath('data.state', 'ready')
        ->assertJsonPath('data.requires_pickup_code', true);

    $realCode = (string) $order->refresh()->pickup_code_encrypted;
    expect($realCode)->toMatch('/^\d{6}$/');
    $wrongCode = $realCode === '000000' ? '111111' : '000000';

    // Błędny kod odbioru -> 422 invalid_pickup_code z remaining_attempts
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ord-pickup-bad-1')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/confirm-pickup", ['pickup_code' => $wrongCode])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'invalid_pickup_code')
        ->assertJsonPath('error.details.remaining_attempts', 4);

    // Poprawny kod -> picked_up
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ord-pickup-good-1')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/confirm-pickup", ['pickup_code' => $realCode])
        ->assertOk()
        ->assertJsonPath('data.state', 'picked_up');

    expect($order->refresh()->state)->toBe(OrderState::PickedUp);

    // Po upływie retencji dane osobowe znikają z API (pseudonymized: true)
    Carbon::setTestNow(now()->addDays(95));
    $this->withToken($token->plainTextToken)
        ->getJson("/api/v1/shop/orders/{$order->public_id}")
        ->assertOk()
        ->assertJsonPath('data.pseudonymized', true)
        ->assertJsonPath('data.contact', null)
        ->assertJsonPath('data.invoice', null);
});

it('locks pickup_code verification after configured max attempts', function (): void {
    shopSetting(SettingKey::ShopIntegrationApi, [
        ...SettingKey::ShopIntegrationApi->default(),
        'pickup_code_max_attempts' => 3,
    ]);

    [$shop, $owner, $loc] = openShop();
    $offer = publishedOffer($owner, $shop, $loc, faunaIds(1)[0], qty: 4);
    $offer->forceFill(['stock_source' => StockSource::Integration, 'stock_synced_at' => now()])->save();

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_lock_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 1, add: true);
    $order = app(SubmitCart::class)->handle($buyer, 'checkout-lock-001', '+48 600 200 300', livingNoticeAccepted: true)[0];

    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'pay-lock-001');
    $gateway = app(FakePaymentGateway::class);
    $body = json_encode([
        'event_id' => 'evt-lock-paid-001',
        'provider_tx_id' => $intent->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => PaymentIntent::STATUS_SUCCEEDED,
        'amount_grosze' => $intent->amount_grosze,
        'currency' => 'PLN',
        'occurred_at' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR);
    app(HandlePaymentWebhook::class)->handle('fake', $body, [
        FakePaymentGateway::SIGNATURE_HEADER => $gateway->signWebhook($body),
    ]);

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'LockTest', ShopApiAbility::values());

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'lock-ready-001')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/ready")
        ->assertOk();

    $realCode = (string) $order->refresh()->pickup_code_encrypted;
    $wrongCode = $realCode === '999999' ? '888888' : '999999';

    $this->withToken($token->plainTextToken)->withHeader('Idempotency-Key', 'lock-bad-001')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/confirm-pickup", ['pickup_code' => $wrongCode])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_pickup_code');

    $this->withToken($token->plainTextToken)->withHeader('Idempotency-Key', 'lock-bad-002')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/confirm-pickup", ['pickup_code' => $wrongCode])
        ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_pickup_code');

    $this->withToken($token->plainTextToken)->withHeader('Idempotency-Key', 'lock-bad-003')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/confirm-pickup", ['pickup_code' => $wrongCode])
        ->assertUnprocessable()->assertJsonPath('error.code', 'pickup_code_locked');

    // Nawet poprawny kod po blokadzie zostaje odrzucony kodem pickup_code_locked
    $this->withToken($token->plainTextToken)->withHeader('Idempotency-Key', 'lock-good-after')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/confirm-pickup", ['pickup_code' => $realCode])
        ->assertUnprocessable()->assertJsonPath('error.code', 'pickup_code_locked');
});

it('cancels paid in-stock order with refund, zeros offer free_qty, suspends in-stock standing and emits status webhook', function (): void {
    shopSetting(SettingKey::ShopInStockPolicy, [
        ...SettingKey::ShopInStockPolicy->default(),
        'cancel_rate_min_orders' => 1,
        'cancel_rate_max_bps' => 500,
    ]);

    [$shop, $owner, $loc] = openShop();
    $offer = publishedOffer($owner, $shop, $loc, faunaIds(1)[0], qty: 5);
    $offer->forceFill(['stock_source' => StockSource::Integration, 'stock_synced_at' => now()])->save();

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_cancel_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $captured = [];
    Http::fake([
        'https://erp.cancel-test.pl/*' => function (HttpClientRequest $req) use (&$captured) {
            $captured[] = $req;

            return Http::response(['ok' => true], 200);
        },
    ]);

    app(SaveShopWebhookEndpoint::class)->handle(
        $owner,
        $shop,
        'https://erp.cancel-test.pl/hook',
        [ShopWebhookEvent::InStockStatusChanged->value],
    );

    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer->id, 2, add: true);
    $order = app(SubmitCart::class)->handle($buyer, 'checkout-cancel-001', '+48 600 300 400', livingNoticeAccepted: true)[0];

    $intent = app(CreatePaymentIntent::class)->handle($buyer, [$order], 'pay-cancel-001');
    $gateway = app(FakePaymentGateway::class);
    $body = json_encode([
        'event_id' => 'evt-cancel-paid-001',
        'provider_tx_id' => $intent->provider_tx_id,
        'event_type' => 'payment.succeeded',
        'status' => PaymentIntent::STATUS_SUCCEEDED,
        'amount_grosze' => $intent->amount_grosze,
        'currency' => 'PLN',
        'occurred_at' => now()->toIso8601String(),
    ], JSON_THROW_ON_ERROR);
    app(HandlePaymentWebhook::class)->handle('fake', $body, [
        FakePaymentGateway::SIGNATURE_HEADER => $gateway->signWebhook($body),
    ]);

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'CancelAPI', ShopApiAbility::values());

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'cancel-in-stock-001')
        ->postJson("/api/v1/shop/orders/{$order->public_id}/cancel", [
            'reason_code' => 'livestock_mortality_or_illness',
            'note' => 'Objawy choroby przed odłowem',
        ])
        ->assertOk()
        ->assertJsonPath('data.state', 'closed')
        ->assertJsonPath('data.refund.amount_grosze', $order->total_grosze)
        ->assertJsonPath('data.cancellation_standing.cancelled_in_stock_count', 1)
        ->assertJsonPath('data.cancellation_standing.in_stock_suspended', true);

    expect($offer->refresh()->free_qty)->toBe(0)
        ->and($shop->refresh()->in_stock_suspended_at)->not->toBeNull()
        ->and(PaymentRefund::where('order_id', $order->id)->exists())->toBeTrue();

    $statusEvent = collect($captured)->first(
        static fn (HttpClientRequest $r): bool => $r->header('X-Aikwarium-Event')[0] === ShopWebhookEvent::InStockStatusChanged->value,
    );
    expect($statusEvent)->not->toBeNull()
        ->and($statusEvent->data()['data']['in_stock_suspended'])->toBeTrue();
});

it('supports approve and reject for to_confirm orders via API', function (): void {
    [$shop, $owner, $loc] = openShop();
    [$id1, $id2] = faunaIds(2);
    $offer1 = publishedOffer($owner, $shop, $loc, $id1, qty: 4);
    $offer2 = publishedOffer($owner, $shop, $loc, $id2, qty: 4);

    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offer1->id, 1, add: true);
    $orderApprove = app(SubmitCart::class)->handle($buyer, 'checkout-toconf-1', '+48 600 400 500', livingNoticeAccepted: true)[0];

    app(ChangeCart::class)->handle($buyer, $offer2->id, 1, add: true);
    $orderReject = app(SubmitCart::class)->handle($buyer, 'checkout-toconf-2', '+48 600 400 500', livingNoticeAccepted: true)[0];

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'OrdersAPI', [ShopApiAbility::OrdersWrite->value]);

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'approve-toconf-1')
        ->postJson("/api/v1/shop/orders/{$orderApprove->public_id}/approve")
        ->assertOk()
        ->assertJsonPath('data.state', 'confirmed');

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'reject-toconf-1')
        ->postJson("/api/v1/shop/orders/{$orderReject->public_id}/reject", [
            'code' => 'brak_aktualnej_oferty',
        ])
        ->assertOk()
        ->assertJsonPath('data.state', 'rejected');
});

it('rotates webhook secret with dual signatures during grace window and single signature afterwards', function (): void {
    Carbon::setTestNow('2026-12-01 10:00:00');

    [$shop, $owner] = openShop();
    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Webhooks', [ShopApiAbility::WebhooksManage->value]);

    $captured = [];
    Http::fake([
        'https://erp.rotate-test.pl/*' => function (HttpClientRequest $req) use (&$captured) {
            $captured[] = $req;

            return Http::response(['ok' => true], 200);
        },
    ]);

    $firstSecret = (string) $this->withToken($token->plainTextToken)
        ->putJson('/api/v1/shop/webhooks/endpoint', [
            'url' => 'https://erp.rotate-test.pl/hook',
            'events' => [ShopWebhookEvent::OrderCreated->value],
        ])
        ->assertOk()
        ->json('data.signing_secret');

    $secondSecret = (string) $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'rotate-secret-001')
        ->postJson('/api/v1/shop/webhooks/rotate-secret')
        ->assertOk()
        ->json('data.signing_secret');

    expect($secondSecret)->not->toBe($firstSecret);

    // Ping w oknie przejściowym: oba sekrety weryfikują podpis
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ping-during-grace')
        ->postJson('/api/v1/shop/webhooks/ping')
        ->assertOk()
        ->assertJsonPath('data.state', ShopWebhookDelivery::STATE_DELIVERED);

    $firstPing = $captured[0];
    $ts1 = (int) $firstPing->header('X-Aikwarium-Timestamp')[0];
    $sig1 = (string) $firstPing->header('X-Aikwarium-Signature')[0];

    expect(WebhookSigner::verify($sig1, $firstPing->body(), $firstSecret, 300, $ts1))->toBeTrue()
        ->and(WebhookSigner::verify($sig1, $firstPing->body(), $secondSecret, 300, $ts1))->toBeTrue();

    // Po upływie okna przejściowego (24h + 1 min): weryfikuje wyłącznie nowy sekret
    Carbon::setTestNow('2026-12-02 10:05:00');

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ping-after-grace')
        ->postJson('/api/v1/shop/webhooks/ping')
        ->assertOk();

    $secondPing = $captured[1];
    $ts2 = (int) $secondPing->header('X-Aikwarium-Timestamp')[0];
    $sig2 = (string) $secondPing->header('X-Aikwarium-Signature')[0];

    expect(WebhookSigner::verify($sig2, $secondPing->body(), $firstSecret, 300, $ts2))->toBeFalse()
        ->and(WebhookSigner::verify($sig2, $secondPing->body(), $secondSecret, 300, $ts2))->toBeTrue();
});

it('blocks private/local SSRF webhook URLs and trips circuit breaker after consecutive failures', function (): void {
    [$shop, $owner] = openShop();
    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'SSRF', [ShopApiAbility::WebhooksManage->value]);

    // Odrzucanie adresów prywatnych, pętli zwrotnej, metadanych chmurowych, localhost, niestandardowego portu oraz prywatnego DNS
    foreach ([
        'https://127.0.0.1/hook',
        'https://10.0.0.5/hook',
        'https://172.16.0.10/hook',
        'https://192.168.1.20/hook',
        'https://169.254.169.254/latest/meta-data',
        'https://[::1]/hook',
        'https://localhost/hook',
        'https://erp.sklep-przyklad.pl:8443/hook',
        'https://private-dns.sklep-przyklad.pl/hook',
    ] as $unsafeUrl) {
        $this->withToken($token->plainTextToken)
            ->putJson('/api/v1/shop/webhooks/endpoint', [
                'url' => $unsafeUrl,
                'events' => [ShopWebhookEvent::OrderCreated->value],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed');
    }

    // W środowisku produkcyjnym (allowHttp = false) także http:// jest odrzucane
    expect(app(WebhookUrlValidator::class)->failureReason('http://erp.sklep-przyklad.pl/hook', allowHttp: false))
        ->not->toBeNull();

    // Ponowienia po 503 i wyłącznik awaryjny po 3 kolejnych błędach
    shopSetting(SettingKey::ShopIntegrationApi, [
        ...SettingKey::ShopIntegrationApi->default(),
        'webhook_backoff_seconds' => [60, 300, 1800],
        'webhook_circuit_breaker_failures' => 3,
    ]);

    Notification::fake();
    Queue::fake([DeliverShopWebhookJob::class]);
    Http::fake([
        'https://erp.awaria-test.pl/*' => Http::response('Service Unavailable', 503),
    ]);

    $this->withToken($token->plainTextToken)
        ->putJson('/api/v1/shop/webhooks/endpoint', [
            'url' => 'https://erp.awaria-test.pl/hook',
            'events' => [ShopWebhookEvent::OrderCreated->value],
        ])
        ->assertOk();

    $pingRes = $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'ping-fail-001')
        ->postJson('/api/v1/shop/webhooks/ping')
        ->assertOk();

    $delivery = ShopWebhookDelivery::where('public_id', $pingRes->json('data.delivery_id'))->firstOrFail();

    // Próba 1 -> failed, zaplanowane ponowienie (backoff 60 s), consecutive_failures = 1
    app()->call([new DeliverShopWebhookJob($delivery->id), 'handle']);
    $delivery->refresh();
    $endpoint = ShopWebhookEndpoint::where('shop_id', $shop->id)->firstOrFail();

    expect($delivery->state)->toBe(ShopWebhookDelivery::STATE_FAILED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_http_status)->toBe(503)
        ->and($delivery->next_attempt_at)->not->toBeNull()
        ->and($endpoint->consecutive_failures)->toBe(1)
        ->and($endpoint->active)->toBeTrue();

    // Próba 2 -> consecutive_failures = 2
    app()->call([new DeliverShopWebhookJob($delivery->id), 'handle']);
    expect($endpoint->refresh()->consecutive_failures)->toBe(2)
        ->and($endpoint->active)->toBeTrue();

    // Próba 3 -> przekroczenie progu 3 -> wyłącznik awaryjny wyłącza endpoint i powiadamia właściciela
    app()->call([new DeliverShopWebhookJob($delivery->id), 'handle']);
    $endpoint->refresh();
    $delivery->refresh();

    expect($endpoint->active)->toBeFalse()
        ->and($endpoint->consecutive_failures)->toBe(3)
        ->and($endpoint->disabled_at)->not->toBeNull()
        ->and($endpoint->disabled_reason)->not->toBeNull()
        ->and($delivery->state)->toBe(ShopWebhookDelivery::STATE_EXHAUSTED);

    Notification::assertSentTo($owner, WebhookEndpointDisabledNotice::class);
});
