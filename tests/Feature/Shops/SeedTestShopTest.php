<?php

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Shops\Actions\SeedTestShop;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopDpaAcceptance;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/** Tworzy małą aktywną partię katalogu obejmującą ryby, bezkręgowce, rośliny, sprzęt, pielęgnację i dekoracje DK. */
function seedSmallTestCatalog(): void
{
    $batch = Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'checksum' => 'seed-test-small-catalog',
        'files' => [],
        'counts' => [],
        'errors' => [],
        'activated_at' => now(),
    ]);

    $items = [
        [Area::Fauna, 'FN0001', 'Gupik Pawie Oczko', 'Poecilia reticulata', null, ['id' => 'FN0001', 'Typ' => 'Ryba']],
        [Area::Fauna, 'FN0011', 'Neon Innesa', 'Paracheirodon innesi', null, ['id' => 'FN0011', 'Typ' => 'Ryba']],
        [Area::Fauna, 'FN0150', 'Krewetka Amano', 'Caridina multidentata', null, ['id' => 'FN0150', 'Typ' => 'Skorupiak']],
        [Area::Flora, 'FL0001', 'Rotala okrągłolistna', 'Rotala rotundifolia', null, ['id' => 'FL0001']],
        [Area::Flora, 'FL0041', 'Anubias niski', 'Anubias barteri var. nana', null, ['id' => 'FL0041']],
        [Area::Equipment, 'SP0001', null, null, 'Ultramax 1000', ['id' => 'SP0001', 'produkt' => 'Ultramax 1000']],
        [Area::Equipment, 'SP0005', null, null, 'Professional 250', ['id' => 'SP0005', 'produkt' => 'Professional 250']],
        [Area::Care, 'CH0001', null, null, 'Aqua-T Handy Blade', ['id' => 'CH0001', 'produkt' => 'Aqua-T Handy Blade']],
        [Area::Decorations, 'DK0001', null, null, 'Skała Dragon Stone', ['id' => 'DK0001', 'produkt' => 'Skała Dragon Stone']],
        [Area::Decorations, 'DK0002', null, null, 'Korzeń Red Moor', ['id' => 'DK0002', 'produkt' => 'Korzeń Red Moor']],
    ];

    foreach ($items as $position => [$area, $legacyId, $namePl, $nameLatin, $productName, $fields]) {
        $record = catalogRecord($area, $legacyId);
        $label = $namePl ?? $productName ?? $legacyId;

        Entry::create([
            'batch_id' => $batch->id,
            'record_id' => $record->id,
            'position' => $position + 1,
            'name_pl' => $namePl,
            'name_latin' => $nameLatin,
            'product_name' => $productName,
            'fields' => $fields,
            'tokens' => [],
            'search_text' => Catalog::fold($label),
        ]);
    }
}

it('creates test shop, accounts, locations, offers, stock items and batches for small catalog', function (): void {
    seedSmallTestCatalog();

    config([
        'app.dev_test_password' => 'SekretTest123!',
        'app.dev_admin_email' => 'admin.lokalny@aikwarium.test',
    ]);

    $admin = User::factory()->admin()->create([
        'email' => 'admin.lokalny@aikwarium.test',
    ]);

    $exitCode = Artisan::call('shops:seed-test');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain(SeedTestShop::OWNER_EMAIL)
        ->and($output)->toContain(SeedTestShop::CUSTOMER_EMAIL)
        ->and($output)->toContain('admin.lokalny@aikwarium.test')
        ->and($output)->not->toContain('SekretTest123!');

    $owner = User::where('email', SeedTestShop::OWNER_EMAIL)->first();
    $customer = User::where('email', SeedTestShop::CUSTOMER_EMAIL)->first();

    expect($owner)->not->toBeNull()
        ->and($customer)->not->toBeNull()
        ->and($owner->hasVerifiedEmail())->toBeTrue()
        ->and($customer->hasVerifiedEmail())->toBeTrue()
        ->and(Hash::check('SekretTest123!', $owner->password))->toBeTrue()
        ->and(Hash::check('SekretTest123!', $customer->password))->toBeTrue()
        ->and(app(AcceptConsents::class)->current($owner))->toBeTrue()
        ->and(app(AcceptConsents::class)->current($customer))->toBeTrue()
        ->and(app(ResolveAccess::class)->handle($customer, Feature::ShopCart)->allowed)->toBeTrue();

    $shop = Shop::where('slug', SeedTestShop::SHOP_SLUG)->first();
    expect($shop)->not->toBeNull()
        ->and($shop->name)->toBe(SeedTestShop::SHOP_NAME)
        ->and($shop->state)->toBe(ShopState::Active)
        ->and($shop->billing_plan)->toBe('backoffice')
        ->and($shop->prohibited_species_declared_at)->not->toBeNull()
        ->and($shop->shop_terms_version)->not->toBeNull()
        ->and($shop->shop_terms_accepted_at)->not->toBeNull()
        ->and(ShopDpaAcceptance::where('shop_id', $shop->id)->exists())->toBeTrue()
        ->and($admin->shops()->whereKey($shop->id)->exists())->toBeTrue()
        ->and(app(ResolveAccess::class)->handle($owner, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id])->allowed)->toBeTrue();

    $merchant = MerchantAccount::where('shop_id', $shop->id)->where('provider', 'fake')->first();
    expect($merchant)->not->toBeNull()
        ->and($merchant->isVerified())->toBeTrue();

    $warsaw = Location::where('shop_id', $shop->id)->where('name', SeedTestShop::LOCATION_WARSAW_NAME)->first();
    $krakow = Location::where('shop_id', $shop->id)->where('name', SeedTestShop::LOCATION_KRAKOW_NAME)->first();

    expect($warsaw)->not->toBeNull()
        ->and($krakow)->not->toBeNull()
        ->and($warsaw->active)->toBeTrue()
        ->and($krakow->active)->toBeTrue();

    if (Schema::hasColumns('shop_locations', [
        'latitude',
        'longitude',
        'delivery_enabled',
        'delivery_radius_km',
        'delivery_fee_grosze',
        'delivery_free_from_grosze',
    ])) {
        expect((bool) $warsaw->getAttribute('delivery_enabled'))->toBeFalse()
            ->and((bool) $krakow->getAttribute('delivery_enabled'))->toBeTrue()
            ->and((int) $krakow->getAttribute('delivery_radius_km'))->toBe(50)
            ->and((int) $krakow->getAttribute('delivery_fee_grosze'))->toBe(1999)
            ->and((int) $krakow->getAttribute('delivery_free_from_grosze'))->toBe(30000);
    }

    $localityClass = 'App\\Domain\\Shops\\Models\\DeliveryLocality';
    if (class_exists($localityClass) && is_subclass_of($localityClass, Model::class) && Schema::hasTable('shop_delivery_localities')) {
        expect($localityClass::query()->count())->toBeGreaterThanOrEqual(35)
            ->and($localityClass::query()->where('name', 'Kraków')->exists())->toBeTrue()
            ->and($localityClass::query()->where('name', 'Tarnów')->exists())->toBeTrue()
            ->and($localityClass::query()->where('name', 'Warszawa')->exists())->toBeTrue();
    }

    $offers = Offer::where('shop_id', $shop->id)->get();
    expect($offers)->toHaveCount(20)
        ->and($offers->every(fn (Offer $o): bool => $o->state === OfferState::Published))->toBeTrue();

    $inStockOffers = $offers->where('stock_source', StockSource::Backoffice);
    $toConfirmOffers = $offers->where('stock_source', StockSource::Manual);

    expect($inStockOffers)->toHaveCount(12)
        ->and($toConfirmOffers)->toHaveCount(8)
        ->and($inStockOffers->where('free_qty', 0)->count())->toBeGreaterThanOrEqual(2)
        ->and($inStockOffers->where('free_qty', '>', 0)->count())->toBeGreaterThanOrEqual(8)
        ->and(StockItem::where('shop_id', $shop->id)->count())->toBe(12)
        ->and(Delivery::where('shop_id', $shop->id)->count())->toBe(2)
        ->and(StockBatch::where('shop_id', $shop->id)->whereNotNull('expires_at')->exists())->toBeTrue()
        ->and(StockBatch::where('shop_id', $shop->id)->whereNotNull('origin_doc_ref')->exists())->toBeTrue();

    $warsawFish = Offer::where('location_id', $warsaw->id)->where('legacy_id', 'FN0001')->firstOrFail();
    $krakowFish = Offer::where('location_id', $krakow->id)->where('legacy_id', 'FN0001')->firstOrFail();
    expect($warsawFish->price_grosze)->not->toBe($krakowFish->price_grosze);

    $publicOffers = app(PublicOffers::class)->forRecords(Area::Fauna, ['FN0150']);
    expect($publicOffers['FN0150'] ?? [])->toHaveCount(2)
        ->and($publicOffers['FN0150'][0]->inStock)->toBeTrue();
});

it('is idempotent on repeated runs', function (): void {
    seedSmallTestCatalog();
    config([
        'app.dev_test_password' => 'SekretTest123!',
        'app.dev_admin_email' => 'admin.lokalny@aikwarium.test',
    ]);
    User::factory()->admin()->create(['email' => 'admin.lokalny@aikwarium.test']);

    expect(Artisan::call('shops:seed-test'))->toBe(0);

    $snapshot = [
        'users' => User::count(),
        'shops' => Shop::count(),
        'members' => Member::count(),
        'locations' => Location::count(),
        'offers' => Offer::count(),
        'stock_items' => StockItem::count(),
        'deliveries' => Delivery::count(),
        'batches' => StockBatch::count(),
        'merchants' => MerchantAccount::count(),
        'dpa' => ShopDpaAcceptance::count(),
    ];

    expect(Artisan::call('shops:seed-test'))->toBe(0);

    expect([
        'users' => User::count(),
        'shops' => Shop::count(),
        'members' => Member::count(),
        'locations' => Location::count(),
        'offers' => Offer::count(),
        'stock_items' => StockItem::count(),
        'deliveries' => Delivery::count(),
        'batches' => StockBatch::count(),
        'merchants' => MerchantAccount::count(),
        'dpa' => ShopDpaAcceptance::count(),
    ])->toBe($snapshot);
});

it('refuses to run in production environment', function (): void {
    config(['app.dev_test_password' => 'SekretTest123!']);

    app()->detectEnvironment(static fn (): string => 'production');
    try {
        $exitCode = Artisan::call('shops:seed-test');
        $output = Artisan::output();
    } finally {
        app()->detectEnvironment(static fn (): string => 'testing');
    }

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('wyłącznie w środowisku lokalnym lub testowym')
        ->and(Shop::where('slug', SeedTestShop::SHOP_SLUG)->exists())->toBeFalse();
});

it('fails with readable error when test password is missing and falls back to dev_admin_password', function (): void {
    config([
        'app.dev_test_password' => null,
        'app.dev_admin_password' => null,
    ]);

    $exitCode = Artisan::call('shops:seed-test');
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Brak skonfigurowanego hasła testowego')
        ->and(Shop::where('slug', SeedTestShop::SHOP_SLUG)->exists())->toBeFalse();

    config([
        'app.dev_test_password' => '',
        'app.dev_admin_password' => 'AdminFallback99!',
    ]);

    $exitCodeFallback = Artisan::call('shops:seed-test');
    $outputFallback = Artisan::output();

    expect($exitCodeFallback)->toBe(0)
        ->and($outputFallback)->not->toContain('AdminFallback99!')
        ->and(Hash::check('AdminFallback99!', User::where('email', SeedTestShop::OWNER_EMAIL)->firstOrFail()->password))->toBeTrue();
});
