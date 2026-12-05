<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Actions\LinkOfferToStockItem;
use App\Domain\Shops\Actions\SaveStockItem;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\VatRate;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::preventStrayRequests();
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);
});

it('looks up stock item, linked offers and stock quantities by manufacturer ean and internal_ean13', function (): void {
    [$shop, $owner, $location] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);
    $faunaId = faunaIds(1)[0];

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_code_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 4);
    $item = app(SaveStockItem::class)->handle($owner, $shop, new StockItemData(
        locationId: $location->id,
        name: 'Neon Innesa',
        area: Area::Fauna,
        legacyId: $faunaId,
        ean: '5901234567893',
        vatRate: VatRate::Rate8,
        retailPriceGrosze: 650,
        sellableQty: 7,
        quarantineQty: 3,
    ));

    app(LinkOfferToStockItem::class)->handle($owner, $item, $offer);
    $item->forceFill(['reserved_qty' => 2])->save();
    $offer->forceFill(['reserved_qty' => 2])->save();

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Skaner mobilny', [ShopApiAbility::StockRead->value]);

    // Wyszukanie po fabrycznym kodzie EAN
    $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/shop/stock/by-code/5901234567893')
        ->assertOk()
        ->assertJsonPath('data.matched_by', 'ean')
        ->assertJsonPath('data.stock_item.id', $item->id)
        ->assertJsonPath('data.stock_item.ean', '5901234567893')
        ->assertJsonPath('data.stock_item.internal_ean13', $item->internal_ean13)
        ->assertJsonPath('data.stock.sellable_qty', 7)
        ->assertJsonPath('data.stock.reserved_qty', 2)
        ->assertJsonPath('data.stock.quarantine_qty', 3)
        ->assertJsonPath('data.stock.total_qty', 12)
        ->assertJsonCount(1, 'data.offers')
        ->assertJsonPath('data.offers.0.offer_id', $offer->id)
        ->assertJsonPath('data.offers.0.ean', '5901234567893')
        ->assertJsonPath('data.offers.0.free_qty', 7);

    // Wyszukanie po wewnętrznym kodzie 29... (internal_ean13)
    $this->withToken($token->plainTextToken)
        ->getJson("/api/v1/shop/stock/by-code/{$item->internal_ean13}")
        ->assertOk()
        ->assertJsonPath('data.matched_by', 'internal_ean13')
        ->assertJsonPath('data.stock_item.id', $item->id)
        ->assertJsonPath('data.stock.sellable_qty', 7)
        ->assertJsonPath('data.stock.reserved_qty', 2)
        ->assertJsonPath('data.stock.quarantine_qty', 3)
        ->assertJsonPath('data.offers.0.offer_id', $offer->id);
});

it('enforces stock:read ability, isolates other shops and returns 404 for missing codes', function (): void {
    [$shopA, $ownerA, $locA] = openShop('5260250274', 'Sklep A');
    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Sklep B');
    app(AcceptShopDpa::class)->handle($ownerA, $shopA);
    app(AcceptShopDpa::class)->handle($ownerB, $shopB);

    $itemB = app(SaveStockItem::class)->handle($ownerB, $shopB, new StockItemData(
        locationId: $locB->id,
        name: 'Towar Sklepu B',
        ean: '4004218733619',
        retailPriceGrosze: 4900,
        sellableQty: 5,
    ));

    // Brak tokenu -> 401
    $this->getJson('/api/v1/shop/stock/by-code/4004218733619')
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    // Token bez stock:read (np. samo orders:read albo stock:write) -> 403 insufficient_scope
    $ordersOnly = app(CreateShopApiToken::class)->handle($ownerA, $shopA, 'Zamówienia', [ShopApiAbility::OrdersRead->value]);
    $writeOnly = app(CreateShopApiToken::class)->handle($ownerA, $shopA, 'Zapis stanów', [ShopApiAbility::StockWrite->value]);

    $this->withToken($ordersOnly->plainTextToken)
        ->getJson('/api/v1/shop/stock/by-code/4004218733619')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'insufficient_scope');

    $this->withToken($writeOnly->plainTextToken)
        ->getJson('/api/v1/shop/stock/by-code/4004218733619')
        ->assertForbidden()
        ->assertJsonPath('error.code', 'insufficient_scope');

    // Token Sklepu A ze stock:read nie widzi kodów Sklepu B (ani EAN, ani internal_ean13) -> 404
    $readTokenA = app(CreateShopApiToken::class)->handle($ownerA, $shopA, 'Odczyt kartoteki', [ShopApiAbility::StockRead->value]);

    $this->withToken($readTokenA->plainTextToken)
        ->getJson('/api/v1/shop/stock/by-code/4004218733619')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($readTokenA->plainTextToken)
        ->getJson("/api/v1/shop/stock/by-code/{$itemB->internal_ean13}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    // Nieistniejący kod -> 404
    $this->withToken($readTokenA->plainTextToken)
        ->getJson('/api/v1/shop/stock/by-code/5905546141239')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');
});

it('supports ean mapping and batch sync validation via Shop API', function (): void {
    [$shop, $owner, $location] = openShop();
    [$id1, $id2] = faunaIds(2);

    $offer1 = publishedOffer($owner, $shop, $location, $id1, qty: 3);
    $offer2 = publishedOffer($owner, $shop, $location, $id2, qty: 5);

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Integracja', [ShopApiAbility::StockWrite->value]);

    $this->withToken($token->plainTextToken)
        ->patchJson("/api/v1/shop/offers/{$offer1->id}/mapping", ['ean' => '5901234567893'])
        ->assertOk()
        ->assertJsonPath('data.ean', '5901234567893');

    $this->withToken($token->plainTextToken)
        ->patchJson("/api/v1/shop/offers/{$offer1->id}/mapping", ['ean' => '5901234567890'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    $this->withToken($token->plainTextToken)
        ->getJson('/api/v1/shop/offers?ean=5901234567893')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.offer_id', $offer1->id)
        ->assertJsonPath('data.0.ean', '5901234567893');

    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'batch-ean-sync-0001')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [
                ['offer_id' => $offer1->id, 'free_qty' => 3, 'ean' => '96385074'],
                ['offer_id' => $offer2->id, 'free_qty' => 4, 'ean' => '96385075'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.updated_count', 1)
        ->assertJsonPath('data.failed_count', 1)
        ->assertJsonPath('data.results.0.status', 'updated')
        ->assertJsonPath('data.results.0.ean', '96385074')
        ->assertJsonPath('data.results.1.status', 'failed')
        ->assertJsonPath('data.results.1.error_code', 'invalid_ean');

    expect($offer1->refresh()->ean)->toBe('96385074')
        ->and($offer2->refresh()->ean)->toBeNull();
});
