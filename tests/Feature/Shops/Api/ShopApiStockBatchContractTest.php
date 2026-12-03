<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\UpdateOfferExternalSku;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-01 11:30:00');
    Http::preventStrayRequests();
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 100]);
});

afterEach(fn () => Carbon::setTestNow());

it('handles physical_minus_reserved, Omnibus price history, promo guard, backoffice guard and partial failures', function (): void {
    [$shop, $owner, $loc] = openShop();
    [$id1, $id2, $id3] = faunaIds(3);

    $offerReserved = publishedOffer($owner, $shop, $loc, $id1, qty: 5);
    $offerReserved->forceFill(['reserved_qty' => 3])->save();
    app(UpdateOfferExternalSku::class)->handle($owner, $offerReserved, 'RYB-NEON-M');

    $offerPromo = publishedOffer($owner, $shop, $loc, $id2, qty: 4);
    app(SetOfferPromotion::class)->handle($owner, $offerPromo, 1000, now(), now()->addDays(2));

    $offerBackoffice = publishedOffer($owner, $shop, $loc, $id3, qty: 2);
    $stockItem = StockItem::create([
        'shop_id' => $shop->id,
        'location_id' => $loc->id,
        'area' => Area::Fauna,
        'legacy_id' => $id3,
        'name' => 'Pozycja magazynowa',
        'retail_price_grosze' => 1500,
        'sellable_qty' => 2,
    ]);
    $offerBackoffice->forceFill([
        'stock_item_id' => $stockItem->id,
        'stock_source' => StockSource::Backoffice,
        'stock_synced_at' => now(),
    ])->save();

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_batch_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'ERP', [ShopApiAbility::StockWrite->value]);
    $initialTermsVersion = $offerReserved->terms_version;
    $historyCountBefore = DB::table('shop_offer_price_history')->where('offer_id', $offerReserved->id)->count();

    Carbon::setTestNow('2026-12-01 11:40:00');

    $response = $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'batch-mixed-0001')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'physical_minus_reserved',
            'source_captured_at' => '2026-12-01T11:39:50Z',
            'items' => [
                [
                    'location_id' => $loc->id,
                    'external_sku' => 'RYB-NEON-M',
                    'physical_qty' => 10,
                    'price_grosze' => 1850,
                ],
                [
                    'offer_id' => $offerPromo->id,
                    'physical_qty' => 6,
                    'price_grosze' => 900, // <= promo 1000
                ],
                [
                    'offer_id' => $offerBackoffice->id,
                    'physical_qty' => 9,
                ],
                [
                    'location_id' => $loc->id,
                    'external_sku' => 'NIEZNANY-KOD',
                    'physical_qty' => 2,
                ],
            ],
        ]);

    $response->assertOk()
        ->assertJsonPath('data.shop_in_stock_eligible', true)
        ->assertJsonPath('data.updated_count', 1)
        ->assertJsonPath('data.unchanged_count', 0)
        ->assertJsonPath('data.failed_count', 3)
        ->assertJsonPath('data.results.0.status', 'updated')
        ->assertJsonPath('data.results.0.free_qty', 7)
        ->assertJsonPath('data.results.0.reserved_qty', 3)
        ->assertJsonPath('data.results.0.price_grosze', 1850)
        ->assertJsonPath('data.results.0.in_stock', true)
        ->assertJsonPath('data.results.1.status', 'failed')
        ->assertJsonPath('data.results.1.error_code', 'price_below_active_promo')
        ->assertJsonPath('data.results.2.status', 'failed')
        ->assertJsonPath('data.results.2.error_code', 'managed_by_backoffice')
        ->assertJsonPath('data.results.3.status', 'failed')
        ->assertJsonPath('data.results.3.error_code', 'offer_mapping_not_found');

    $offerReserved->refresh();
    expect($offerReserved->free_qty)->toBe(7)
        ->and($offerReserved->price_grosze)->toBe(1850)
        ->and($offerReserved->terms_version)->toBe($initialTermsVersion + 1)
        ->and($offerReserved->stock_source)->toBe(StockSource::Integration)
        ->and(DB::table('shop_offer_price_history')->where('offer_id', $offerReserved->id)->count())->toBe($historyCountBefore + 1);

    // Oferta magazynowa i promocyjna pozostały nienaruszone
    expect($offerBackoffice->refresh()->free_qty)->toBe(2)
        ->and($offerPromo->refresh()->price_grosze)->toBe(1500);
});

it('automatically degrades in-stock status after freshness threshold and restores it on next sync', function (): void {
    Carbon::setTestNow('2026-12-01 12:00:00');

    [$shop, $owner, $loc] = openShop();
    $legacyId = faunaIds(1)[0];
    $offer = publishedOffer($owner, $shop, $loc, $legacyId, qty: 4);

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'm_fresh_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $token = app(CreateShopApiToken::class)->handle($owner, $shop, 'Konektor', [ShopApiAbility::StockWrite->value]);
    $publicOffers = app(PublicOffers::class);

    // Przed synchronizacją: manual -> inStock = false
    expect($publicOffers->forRecords(Area::Fauna, [$legacyId])[$legacyId][0]->inStock)->toBeFalse();

    // Synchronizacja -> inStock = true
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'fresh-sync-0001')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 8]],
        ])
        ->assertOk()
        ->assertJsonPath('data.results.0.in_stock', true);

    expect($publicOffers->forRecords(Area::Fauna, [$legacyId])[$legacyId][0]->inStock)->toBeTrue();

    // Przesunięcie czasu o integration_freshness_minutes + 1 (15 + 1 = 16 min) -> automatyczna utrata „Na stanie”
    Carbon::setTestNow('2026-12-01 12:16:00');
    expect($publicOffers->forRecords(Area::Fauna, [$legacyId])[$legacyId][0]->inStock)->toBeFalse();

    // Kolejny wsad z tą samą ilością (unchanged) odświeża stock_synced_at i przywraca „Na stanie”
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'fresh-sync-0002')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 8]],
        ])
        ->assertOk()
        ->assertJsonPath('data.unchanged_count', 1)
        ->assertJsonPath('data.results.0.status', 'unchanged')
        ->assertJsonPath('data.results.0.in_stock', true);

    expect($publicOffers->forRecords(Area::Fauna, [$legacyId])[$legacyId][0]->inStock)->toBeTrue();

    // Przeterminowany znacznik source_captured_at -> 422 stale_source_snapshot
    $this->withToken($token->plainTextToken)
        ->withHeader('Idempotency-Key', 'fresh-sync-0003')
        ->postJson('/api/v1/shop/stock/batch', [
            'quantity_mode' => 'explicit_free',
            'source_captured_at' => '2026-12-01T11:50:00Z',
            'items' => [['offer_id' => $offer->id, 'free_qty' => 8]],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'stale_source_snapshot');
});
