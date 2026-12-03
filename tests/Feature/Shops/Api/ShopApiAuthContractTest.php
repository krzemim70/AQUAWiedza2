<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Actions\RevokeShopApiToken;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\ShopState;
use App\Http\Controllers\Api\V1\Shop\ShopStatusController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);
});

afterEach(fn () => Carbon::setTestNow());

it('rejects missing, invalid, revoked and expired tokens with a unified 401 envelope', function (): void {
    [$shop, $owner] = openShop();
    $shop->forceFill(['state' => ShopState::Active, 'activated_at' => now()])->save();

    $this->getJson('/api/v1/shop/status')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated')
        ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);

    $this->withToken('akw_shop_invalid_token_value')
        ->getJson('/api/v1/shop/status')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    $created = app(CreateShopApiToken::class)->handle($owner, $shop, 'Integracja ERP', [ShopApiAbility::StockWrite->value]);
    expect($created->plainTextToken)->toContain('akw_shop_');

    $this->withToken($created->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertOk()
        ->assertJsonPath('data.shop_id', $shop->id)
        ->assertJsonPath('data.token.name', 'Integracja ERP');

    app(RevokeShopApiToken::class)->handle($owner, $shop, (int) $created->token->getKey());

    $this->withToken($created->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    Carbon::setTestNow('2026-12-01 10:00:00');
    $expiring = app(CreateShopApiToken::class)->handle(
        $owner,
        $shop,
        'Krótki token',
        [ShopApiAbility::StockWrite->value],
        now()->addHour(),
    );

    $this->withToken($expiring->plainTextToken)->getJson('/api/v1/shop/status')->assertOk();

    Carbon::setTestNow('2026-12-01 11:05:00');
    $this->withToken($expiring->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');
});

it('enforces token abilities and shop suspension rules', function (): void {
    [$shop, $owner, $loc] = openShop();
    $offer = publishedOffer($owner, $shop, $loc, faunaIds(1)[0], qty: 5);
    $shop->refresh();

    $stockOnly = app(CreateShopApiToken::class)->handle($owner, $shop, 'Magazyn', [ShopApiAbility::StockWrite->value]);

    $this->withToken($stockOnly->plainTextToken)
        ->getJson('/api/v1/shop/orders')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'insufficient_scope');

    $this->withToken($stockOnly->plainTextToken)
        ->getJson('/api/v1/shop/webhooks/endpoint')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'insufficient_scope');

    // Wstrzymany sklep: zablokowane zapisy stanów/mapowania i zatwierdzanie nowych zamówień, ale dozwolony odczyt.
    $full = app(CreateShopApiToken::class)->handle($owner, $shop, 'Pełny', ShopApiAbility::values());
    $shop->forceFill(['state' => ShopState::Suspended])->save();

    $this->withToken($full->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertOk()
        ->assertJsonPath('data.state', 'suspended');

    $this->withToken($full->plainTextToken)
        ->getJson('/api/v1/shop/orders')
        ->assertOk();

    $this->withToken($full->plainTextToken)
        ->patchJson("/api/v1/shop/offers/{$offer->id}/mapping", ['external_sku' => 'SKU-1'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'shop_suspended');

    $this->withToken($full->plainTextToken)
        ->withHeader('Idempotency-Key', 'batch-suspended-1')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 3]],
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'shop_suspended');

    // Zakończony sklep: pełna blokada API.
    $shop->forceFill(['state' => ShopState::Ended])->save();
    $this->withToken($full->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'shop_suspended');
});

it('isolates offers and orders between shops and supports external_sku mapping', function (): void {
    [$shopA, $ownerA, $locA] = openShop('5260250274', 'Sklep A');
    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Sklep B');
    [$id1, $id2] = faunaIds(2);

    $offerA1 = publishedOffer($ownerA, $shopA, $locA, $id1, qty: 4);
    $offerA2 = publishedOffer($ownerA, $shopA, $locA, $id2, qty: 6);
    $offerB = publishedOffer($ownerB, $shopB, $locB, $id1, qty: 5);

    MerchantAccount::create([
        'shop_id' => $shopA->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_a',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    // Zamówienie w sklepie B
    $buyer = aquarist();
    app(ChangeCart::class)->handle($buyer, $offerB->id, 1, add: true);
    $ordersB = app(SubmitCart::class)->handle($buyer, 'checkout-shop-b-1', '+48 600 111 222', livingNoticeAccepted: true);
    $orderB = $ordersB[0];

    $tokenA = app(CreateShopApiToken::class)->handle($ownerA, $shopA, 'Sklep A', ShopApiAbility::values());

    // Sklep A nie widzi ofert ani zamówień sklepu B
    $this->withToken($tokenA->plainTextToken)
        ->patchJson("/api/v1/shop/offers/{$offerB->id}/mapping", ['external_sku' => 'OBCY-SKU'])
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($tokenA->plainTextToken)
        ->getJson("/api/v1/shop/orders/{$orderB->public_id}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($tokenA->plainTextToken)
        ->withHeader('Idempotency-Key', 'cross-shop-approve-1')
        ->postJson("/api/v1/shop/orders/{$orderB->public_id}/approve")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    // Mapowanie external_sku + unikalność w placówce + kursorowa paginacja ofert
    $this->withToken($tokenA->plainTextToken)
        ->patchJson("/api/v1/shop/offers/{$offerA1->id}/mapping", ['external_sku' => 'RYB-001'])
        ->assertOk()
        ->assertJsonPath('data.external_sku', 'RYB-001');

    $this->withToken($tokenA->plainTextToken)
        ->patchJson("/api/v1/shop/offers/{$offerA2->id}/mapping", ['external_sku' => 'RYB-001'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    $page1 = $this->withToken($tokenA->plainTextToken)
        ->getJson('/api/v1/shop/offers?per_page=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.has_more', true);

    $nextCursor = $page1->json('meta.next_cursor');

    $this->withToken($tokenA->plainTextToken)
        ->getJson("/api/v1/shop/offers?per_page=1&cursor={$nextCursor}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.offer_id', $offerA2->id)
        ->assertJsonPath('meta.has_more', false);
});

it('returns a JSON 500 envelope without HTML on unhandled exceptions when debug is disabled', function (): void {
    [$shop, $owner] = openShop();
    $shop->forceFill(['state' => ShopState::Active, 'activated_at' => now()])->save();
    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Test 500', ShopApiAbility::values());

    config(['app.debug' => false]);

    $this->app->bind(ShopStatusController::class, static function (): object {
        return new class
        {
            public function __invoke(): never
            {
                throw new RuntimeException('Awaria wewnętrzna testowa');
            }
        };
    });

    $response = $this->withToken($token->plainTextToken)
        ->get('/api/v1/shop/status');

    $response->assertStatus(500)
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonPath('error.code', 'internal_error')
        ->assertJsonPath('error.message', 'Wystąpił wewnętrzny błąd serwera.')
        ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);

    expect($response->getContent())->not->toContain('<html');
});
