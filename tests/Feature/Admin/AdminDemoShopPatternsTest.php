<?php

use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Shops\Actions\GrantActivationException;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Resources\Batches\BatchResource;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Resources\Entries\Pages\ListEntries;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Widgets\OrderStatsWidget;
use App\Filament\Resources\Photos\Pages\ListPhotos;
use App\Filament\Resources\Photos\PhotoResource;
use App\Filament\Resources\RecordSpecs\Pages\ListRecordSpecs;
use App\Filament\Resources\RecordSpecs\RecordSpecResource;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\SeoEntries\SeoEntryResource;
use App\Filament\Resources\ShopApplications\Pages\ListShopApplications;
use App\Filament\Resources\ShopApplications\ShopApplicationResource;
use App\Filament\Resources\Shops\Pages\ListShops;
use App\Filament\Resources\Shops\Pages\ViewShop;
use App\Filament\Resources\Shops\RelationManagers\ActivationExceptionsRelationManager;
use App\Filament\Resources\Shops\RelationManagers\LocationsRelationManager;
use App\Filament\Resources\Shops\ShopResource;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

function actingAsAdminDemo(): User
{
    $admin = User::factory()->admin()->create();
    Filament::setCurrentPanel('admin');
    test()->actingAs($admin, 'admin');
    Filament::bootCurrentPanel();

    return $admin;
}

function makeOrderForDemo(User $customer, int $shopId, int $locationId, OrderState $state, int $totalGrosze, ?string $ean = null): Order
{
    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => 'demo-'.bin2hex(random_bytes(8)),
        'business_date' => now()->toDateString(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);

    return Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shopId,
        'location_id' => $locationId,
        'user_id' => $customer->id,
        'state' => $state,
        'version' => 1,
        'total_grosze' => $totalGrosze,
        'ean13' => $ean,
    ]);
}

it('returns accurate navigation badges and colors for admin resources', function () {
    actingAsAdminDemo();

    $applicant1 = User::factory()->shop()->create();
    $applicant2 = User::factory()->shop()->create();
    ShopApplication::create([
        'user_id' => $applicant1->id,
        'company_name' => 'Sklep Oczekujący 1',
        'nip' => '5260250274',
        'address' => 'ul. Testowa 1',
        'phone' => '500100100',
        'status' => ShopApplication::PENDING,
    ]);
    ShopApplication::create([
        'user_id' => $applicant2->id,
        'company_name' => 'Sklep Zatwierdzony',
        'nip' => '7740001454',
        'address' => 'ul. Testowa 2',
        'phone' => '500100200',
        'status' => ShopApplication::APPROVED,
    ]);

    [$shop, , $location] = openShop('1234563218', 'Sklep Zamówienia');
    $customer = aquarist();
    makeOrderForDemo($customer, $shop->id, $location->id, OrderState::New, 2500);
    makeOrderForDemo($customer, $shop->id, $location->id, OrderState::New, 3500);
    makeOrderForDemo($customer, $shop->id, $location->id, OrderState::Confirmed, 4000);

    $record1 = Record::firstOrCreate(['area' => Area::Equipment, 'legacy_id' => 'SP9701']);
    $record2 = Record::firstOrCreate(['area' => Area::Equipment, 'legacy_id' => 'SP9702']);
    Photo::create(['record_id' => $record1->id, 'url' => 'https://example.test/p1.jpg', 'verified' => false]);
    Photo::create(['record_id' => $record2->id, 'url' => 'https://example.test/p2.jpg', 'verified' => true, 'verified_at' => now()]);

    Batch::create(['state' => Batch::PENDING, 'files' => [], 'counts' => [], 'errors' => []]);
    Batch::create(['state' => Batch::FAILED, 'files' => [], 'counts' => [], 'errors' => ['Błąd']]);

    $draftSpec = RecordSpec::create([
        'record_id' => $record1->id,
        'status' => RecordSpecStatus::Draft,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Karta producenta 1',
        'evidence_quote' => 'Moc 12 W',
        'ean' => '5901111222333',
        'attributes' => ['power_w' => 12],
    ]);

    expect(ShopApplicationResource::getNavigationBadge())->toBe('1')
        ->and(ShopApplicationResource::getNavigationBadgeColor())->toBe('warning')
        ->and(OrderResource::getNavigationBadge())->toBe('2')
        ->and(OrderResource::getNavigationBadgeColor())->toBe('info')
        ->and(PhotoResource::getNavigationBadge())->toBe('1')
        ->and(PhotoResource::getNavigationBadgeColor())->toBe('warning')
        ->and(BatchResource::getNavigationBadge())->toBe('1')
        ->and(BatchResource::getNavigationBadgeColor())->toBe('info')
        ->and(RecordSpecResource::getNavigationBadge())->toBe('1')
        ->and(RecordSpecResource::getNavigationBadgeColor())->toBe('warning');

    RecordSpec::create([
        'record_id' => $record2->id,
        'status' => RecordSpecStatus::Disabled,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Karta producenta 2',
        'evidence_quote' => 'Moc 20 W',
        'ean' => '5904444555666',
        'attributes' => ['power_w' => 20],
        'disabled_reason' => 'Zmiana opisu',
        'disabled_at' => now(),
    ]);

    expect($draftSpec->exists)->toBeTrue()
        ->and(RecordSpecResource::getNavigationBadge())->toBe('2')
        ->and(RecordSpecResource::getNavigationBadgeColor())->toBe('danger');
});

it('finds users, shops, shop applications, orders, entries, specs and seo entries via global search without leaking customer contacts', function () {
    actingAsAdminDemo();

    $user = User::factory()->create([
        'name' => 'Karol Szukany',
        'email' => 'karol.szukany@example.test',
    ]);

    [$shop, , $location] = openShop('5260250274', 'Rafa Globalna Sp. z o.o.');

    $applicant = User::factory()->shop()->create();
    $application = ShopApplication::create([
        'user_id' => $applicant->id,
        'company_name' => 'Zgloszenie Globalne S.A.',
        'nip' => '7740001454',
        'address' => 'ul. Rybna 1',
        'phone' => '501000999',
    ]);

    $order = makeOrderForDemo($user, $shop->id, $location->id, OrderState::Confirmed, 5500, '5907778889991');
    $order->contact()->create([
        'nick' => 'PoufnyKontaktNick777',
        'email' => 'poufny.kontakt.777@example.test',
        'phone' => '+48 777 666 555',
    ]);

    $batch = Batch::query()->active()->first() ?? Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'files' => [],
        'counts' => ['fauna' => 1],
        'errors' => [],
        'activated_at' => now(),
    ]);

    $entryRecord = Record::firstOrCreate(['area' => Area::Fauna, 'legacy_id' => 'FN9711']);
    $entry = Entry::create([
        'batch_id' => $batch->id,
        'record_id' => $entryRecord->id,
        'position' => 9711,
        'name_pl' => 'Żaglowiec skalar',
        'name_latin' => 'Pterophyllum scalare',
        'fields' => ['Nazwa polska' => 'Żaglowiec skalar'],
        'tokens' => [],
        'search_text' => Catalog::fold('Żaglowiec skalar Pterophyllum scalare'),
    ]);

    $specRecord = Record::firstOrCreate(['area' => Area::Equipment, 'legacy_id' => 'SP9711']);
    $spec = RecordSpec::create([
        'record_id' => $specRecord->id,
        'status' => RecordSpecStatus::Draft,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Etykieta filtra',
        'evidence_quote' => 'Wydajność 500 l/h',
        'ean' => '5901239874561',
        'attributes' => ['flow_l_h' => 500],
    ]);

    $seoEntry = SeoEntry::create([
        'path' => '/doradca',
        'kind' => SeoEntry::KIND_PAGE,
        'title' => 'Unikalny Tytul Doradcy SEO',
        'description' => 'Opis strony doradcy akwarystycznego.',
        'version' => 1,
    ]);

    $userResults = UserResource::getGlobalSearchResults('karol.szukany@example.test');
    expect($userResults)->toHaveCount(1)
        ->and($userResults->first()->url)->toContain("/admin/uzytkownicy/{$user->id}");

    $shopResults = ShopResource::getGlobalSearchResults('Rafa Globalna');
    expect($shopResults)->toHaveCount(1)
        ->and($shopResults->first()->url)->toContain("/admin/sklepy/{$shop->id}");

    $appResults = ShopApplicationResource::getGlobalSearchResults('Zgloszenie Globalne');
    expect($appResults)->toHaveCount(1)
        ->and($appResults->first()->url)->toContain('/admin/zgloszenia-sklepow')
        ->and($appResults->first()->url)->toContain('search=7740001454');

    $orderResults = OrderResource::getGlobalSearchResults('5907778889991');
    expect($orderResults)->toHaveCount(1)
        ->and($orderResults->first()->url)->toContain("/admin/zamowienia/{$order->id}");

    expect(OrderResource::getGlobalSearchResults('PoufnyKontaktNick777'))->toHaveCount(0)
        ->and(OrderResource::getGlobalSearchResults('poufny.kontakt.777@example.test'))->toHaveCount(0)
        ->and(OrderResource::getGlobalSearchResults('+48 777 666 555'))->toHaveCount(0);

    $entryById = EntryResource::getGlobalSearchResults('FN9711');
    $entryByName = EntryResource::getGlobalSearchResults('Żaglowiec');
    expect($entryById)->toHaveCount(1)
        ->and($entryById->first()->url)->toContain("/admin/baza-wiedzy/{$entry->id}")
        ->and($entryByName)->toHaveCount(1);

    $specResults = RecordSpecResource::getGlobalSearchResults('5901239874561');
    expect($specResults)->toHaveCount(1)
        ->and($specResults->first()->url)->toContain("/admin/specyfikacje/{$spec->id}/edit");

    $seoResults = SeoEntryResource::getGlobalSearchResults('Unikalny Tytul Doradcy');
    expect($seoResults)->toHaveCount(1)
        ->and($seoResults->first()->url)->toContain("/admin/seo/{$seoEntry->id}/edit");

    expect($application->exists)->toBeTrue();
});

it('supports tabs, OrderStatsWidget, order Sum summarizer and bulk verification of record specs', function () {
    $admin = actingAsAdminDemo();
    [$shop, , $location] = openShop('5260250274', 'Sklep Podsumowanie');
    $customer = aquarist();

    $newOrder = makeOrderForDemo($customer, $shop->id, $location->id, OrderState::New, 1500, '5900000000011');
    $pickedUpOrder = makeOrderForDemo($customer, $shop->id, $location->id, OrderState::PickedUp, 2000, '5900000000022');
    $rejectedOrder = makeOrderForDemo($customer, $shop->id, $location->id, OrderState::Rejected, 9900, '5900000000033');

    Livewire::test(OrderStatsWidget::class)
        ->assertSee('Nowe zamówienia')
        ->assertSee('W realizacji')
        ->assertSee('35,00 zł');

    Livewire::test(ListOrders::class)
        ->assertTableColumnSummarySet('total_grosze', 'total_sum', 13400)
        ->set('activeTab', 'new')
        ->assertCanSeeTableRecords([$newOrder])
        ->assertCanNotSeeTableRecords([$pickedUpOrder, $rejectedOrder])
        ->set('activeTab', 'picked_up')
        ->assertCanSeeTableRecords([$pickedUpOrder])
        ->assertCanNotSeeTableRecords([$newOrder]);

    $record1 = Record::firstOrCreate(['area' => Area::Equipment, 'legacy_id' => 'SP9721']);
    $record2 = Record::firstOrCreate(['area' => Area::Equipment, 'legacy_id' => 'SP9722']);
    $spec1 = RecordSpec::create([
        'record_id' => $record1->id,
        'status' => RecordSpecStatus::Draft,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Karta filtra 1',
        'evidence_quote' => 'Moc 10 W',
        'ean' => '5901112223334',
        'attributes' => ['power_w' => 10],
    ]);
    $spec2 = RecordSpec::create([
        'record_id' => $record2->id,
        'status' => RecordSpecStatus::Draft,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Karta filtra 2',
        'evidence_quote' => 'Moc 15 W',
        'ean' => '5901112223335',
        'attributes' => ['power_w' => 15],
    ]);

    Livewire::test(ListRecordSpecs::class)
        ->set('activeTab', 'draft')
        ->assertCanSeeTableRecords([$spec1, $spec2])
        ->callTableBulkAction('verifySelected', [$spec1, $spec2]);

    $spec1->refresh();
    $spec2->refresh();

    expect($spec1->status)->toBe(RecordSpecStatus::Verified)
        ->and($spec1->verified_by)->toBe($admin->id)
        ->and($spec2->status)->toBe(RecordSpecStatus::Verified)
        ->and($spec2->verified_by)->toBe($admin->id);
});

it('renders ViewShop with locations and activation exceptions relation managers and tabs on list pages', function () {
    $admin = actingAsAdminDemo();
    [$shop, , $location] = openShop('5260250274', 'Sklep Widok Szczegółowy');

    $exception = app(GrantActivationException::class)->handle(
        $admin,
        $shop,
        now()->subHour(),
        now()->addDays(14),
        'Pilotażowy start sklepu',
    );
    $shop->refresh();

    $this->actingAs($admin, 'admin')
        ->get("/admin/sklepy/{$shop->id}")
        ->assertOk()
        ->assertSee('Sklep Widok Szczegółowy')
        ->assertSee('5260250274');

    Livewire::test(LocationsRelationManager::class, [
        'ownerRecord' => $shop,
        'pageClass' => ViewShop::class,
    ])
        ->assertCanSeeTableRecords([$location])
        ->assertSee('Poznań');

    Livewire::test(ActivationExceptionsRelationManager::class, [
        'ownerRecord' => $shop,
        'pageClass' => ViewShop::class,
    ])
        ->assertCanSeeTableRecords([$exception])
        ->assertSee('Pilotażowy start sklepu');

    Livewire::test(ListShops::class)
        ->set('activeTab', $shop->state === ShopState::Active ? 'active' : 'preparation')
        ->assertCanSeeTableRecords([$shop]);

    $suspendedUser = User::factory()->create(['suspended_at' => now()]);
    Livewire::test(ListUsers::class)
        ->set('activeTab', 'suspended')
        ->assertCanSeeTableRecords([$suspendedUser]);

    $pendingApp = ShopApplication::create([
        'user_id' => User::factory()->shop()->create()->id,
        'company_name' => 'Nowe Zgłoszenie Tab',
        'nip' => '7740001454',
        'address' => 'ul. Nowa 1',
        'phone' => '500600700',
    ]);
    Livewire::test(ListShopApplications::class)
        ->set('activeTab', 'pending')
        ->assertCanSeeTableRecords([$pendingApp]);

    $hiddenReview = Review::create([
        'shop_id' => $shop->id,
        'rating' => 1,
        'comment' => 'Ukryty komentarz',
        'hidden_reason' => 'Spam',
    ]);
    Livewire::test(ListReviews::class)
        ->set('activeTab', 'hidden')
        ->assertCanSeeTableRecords([$hiddenReview]);

    $batch = Batch::query()->active()->first() ?? Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'files' => [],
        'counts' => ['care' => 1],
        'errors' => [],
        'activated_at' => now(),
    ]);
    $careRecord = Record::firstOrCreate(['area' => Area::Care, 'legacy_id' => 'CH9721']);
    $careEntry = Entry::create([
        'batch_id' => $batch->id,
        'record_id' => $careRecord->id,
        'position' => 9721,
        'product_name' => 'Preparat Testowy',
        'fields' => ['produkt' => 'Preparat Testowy'],
        'tokens' => [],
        'search_text' => Catalog::fold('Preparat Testowy'),
    ]);
    Livewire::test(ListEntries::class)
        ->set('activeTab', Area::Care->value)
        ->assertCanSeeTableRecords([$careEntry]);

    $unverifiedPhoto = Photo::create([
        'record_id' => $careRecord->id,
        'url' => 'https://example.test/tab-photo.jpg',
        'verified' => false,
    ]);
    Livewire::test(ListPhotos::class)
        ->set('activeTab', 'unverified')
        ->assertCanSeeTableRecords([$unverifiedPhoto]);
});
