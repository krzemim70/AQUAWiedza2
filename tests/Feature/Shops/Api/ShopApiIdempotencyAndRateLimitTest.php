<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\StockMovement;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);
});

it('enforces Idempotency-Key presence, replays identical requests and rejects payload mismatches', function (): void {
    [$shop, $owner, $loc] = openShop();
    $offer = publishedOffer($owner, $shop, $loc, faunaIds(1)[0], qty: 5);
    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Idem', [ShopApiAbility::StockWrite->value]);

    // Brak Idempotency-Key -> 400
    $this->withToken($token->plainTextToken)
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 11]],
        ])
        ->assertBadRequest()
        ->assertJsonPath('error.code', 'missing_idempotency_key');

    $payload = [
        'quantity_mode' => 'explicit_free',
        'items' => [['offer_id' => $offer->id, 'free_qty' => 11]],
    ];

    $first = $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'idem-key-0001')
        ->postJson('/api/v1/shop/stock/batch', $payload)
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1);

    expect($first->headers->get('Idempotency-Replayed'))->toBeNull();
    $movementsAfterFirst = StockMovement::where('offer_id', $offer->id)->where('kind', 'api_sync')->count();
    expect($movementsAfterFirst)->toBe(1);

    // Powtórzenie z tym samym kluczem i ciałem -> ta sama odpowiedź z Idempotency-Replayed: true i bez nowego ruchu
    $replay = $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'idem-key-0001')
        ->postJson('/api/v1/shop/stock/batch', $payload)
        ->assertOk()
        ->assertHeader('Idempotency-Replayed', 'true');

    expect($replay->json())->toEqual($first->json())
        ->and(StockMovement::where('offer_id', $offer->id)->where('kind', 'api_sync')->count())->toBe(1);

    // Ten sam klucz, ale inne ciało -> 409 idempotency_key_payload_mismatch
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'idem-key-0001')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 12]],
        ])
        ->assertConflict()
        ->assertJsonPath('error.code', 'idempotency_key_payload_mismatch');
});

it('rejects malformed JSON and payloads exceeding max_payload_bytes', function (): void {
    [$shop, $owner] = openShop();
    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Payload', [ShopApiAbility::StockWrite->value]);

    // Uszkodzony JSON -> 400 malformed_json
    $this->call('POST', '/api/v1/shop/stock/batch', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token->plainTextToken,
        'HTTP_IDEMPOTENCY_KEY' => 'bad-json-0001',
    ], '{"broken": [')
        ->assertBadRequest()
        ->assertJsonPath('error.code', 'malformed_json');

    // Przekroczenie limitu rozmiaru (ustawiamy 16384 B) -> 413 payload_too_large
    shopSetting(SettingKey::ShopIntegrationApi, [
        ...SettingKey::ShopIntegrationApi->default(),
        'max_payload_bytes' => 16384,
    ]);

    $oversizedBody = json_encode([
        'quantity_mode' => 'explicit_free',
        'padding' => str_repeat('x', 20000),
        'items' => [],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', '/api/v1/shop/stock/batch', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token->plainTextToken,
        'HTTP_IDEMPOTENCY_KEY' => 'oversize-0001',
    ], $oversizedBody)
        ->assertStatus(413)
        ->assertJsonPath('error.code', 'payload_too_large');
});

it('enforces per-shop rate limits for stock batch and standard endpoints with Retry-After header', function (): void {
    [$shop, $owner, $loc] = openShop();
    $offer = publishedOffer($owner, $shop, $loc, faunaIds(1)[0], qty: 5);
    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Rate', ShopApiAbility::values());

    shopSetting(SettingKey::ShopIntegrationApi, [
        ...SettingKey::ShopIntegrationApi->default(),
        'requests_per_minute' => 10,
        'stock_batch_per_minute' => 2,
    ]);

    // Limit stock_batch_per_minute = 2
    for ($i = 1; $i <= 2; $i++) {
        $this->withToken($token->plainTextToken)
            ->withHeader('Idempotency-Key', "batch-rate-000{$i}")
            ->postJson('/api/v1/shop/stock/batch', [
                'quantity_mode' => 'explicit_free',
                'items' => [['offer_id' => $offer->id, 'free_qty' => $i]],
            ])
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '2');
    }

    $blockedBatch = $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'batch-rate-0003')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 3]],
        ])
        ->assertTooManyRequests()
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    expect($blockedBatch->headers->has('Retry-After'))->toBeTrue();

    // Limit requests_per_minute = 10 na GET /status
    for ($i = 1; $i <= 10; $i++) {
        $this->withToken($token->plainTextToken)
            ->getJson('/api/v1/shop/status')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '10');
    }

    $blockedStatus = $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/shop/status')
        ->assertTooManyRequests()
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    expect($blockedStatus->headers->has('Retry-After'))->toBeTrue();
});
