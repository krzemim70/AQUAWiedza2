<?php

use App\Domain\IdentityAccess\Actions\ApproveShopApplication;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderEvent;
use App\Domain\Shops\Models\OrderItem;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Review;
use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\SettingsPage;
use App\Filament\Resources\Batches\Pages\ListBatches;
use App\Filament\Resources\Entries\Pages\ViewEntry;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Photos\Pages\ListPhotos;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Resources\ShopApplications\Pages\ListShopApplications;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

function actingAsAdminUx(): User
{
    $secret = 'JBSWY3DPEHPK3PXP';
    $admin = User::factory()->admin()->create();
    $admin->saveAppAuthenticationSecret($secret);
    Filament::setCurrentPanel('admin');
    test()->actingAs($admin, 'admin');
    Filament::bootCurrentPanel();

    return $admin;
}

function makeOrderForAdminUx(User $customer, int $shopId, int $locationId, OrderState $state = OrderState::Confirmed, ?string $ean = null): Order
{
    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => 'ux-'.bin2hex(random_bytes(8)),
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
        'total_grosze' => 4500,
        'ean13' => $ean,
    ]);
}

it('filters and searches reviews by visibility, rating and comment', function () {
    actingAsAdminUx();
    [$shop] = openShop('5260250274', 'Sklep Opinie');

    $visibleHigh = Review::create([
        'shop_id' => $shop->id,
        'rating' => 5,
        'comment' => 'Świetna kondycja krewetek i fachowa obsługa',
    ]);
    $hiddenLow = Review::create([
        'shop_id' => $shop->id,
        'rating' => 2,
        'comment' => 'Długie oczekiwanie przy odbiorze',
        'hidden_reason' => 'Wulgaryzmy w treści',
    ]);

    Livewire::test(ListReviews::class)
        ->filterTable('visible', false)
        ->assertCanSeeTableRecords([$hiddenLow])
        ->assertCanNotSeeTableRecords([$visibleHigh])
        ->resetTableFilters()
        ->filterTable('rating', '5')
        ->assertCanSeeTableRecords([$visibleHigh])
        ->assertCanNotSeeTableRecords([$hiddenLow])
        ->resetTableFilters()
        ->searchTable('kondycja krewetek')
        ->assertCanSeeTableRecords([$visibleHigh])
        ->assertCanNotSeeTableRecords([$hiddenLow]);
});

it('filters batches by state and opens full error list modal when batch has over 10 errors', function () {
    actingAsAdminUx();

    $errors = array_map(fn (int $i): string => "Błąd importu nr {$i}", range(1, 15));

    $failedBatch = Batch::create([
        'state' => Batch::FAILED,
        'files' => [],
        'counts' => [],
        'errors' => $errors,
    ]);
    $pendingBatch = Batch::create([
        'state' => Batch::PENDING,
        'files' => [],
        'counts' => ['fauna' => 10],
        'errors' => [],
    ]);

    $list = Livewire::test(ListBatches::class)
        ->filterTable('state', Batch::FAILED)
        ->assertCanSeeTableRecords([$failedBatch])
        ->assertCanNotSeeTableRecords([$pendingBatch])
        ->resetTableFilters()
        ->assertTableActionVisible('showErrors', $failedBatch)
        ->assertTableActionHidden('showErrors', $pendingBatch)
        ->mountTableAction('showErrors', $failedBatch);

    // modale akcji tabeli trafiają do odpowiedzi Livewire jako fragment (partial), nie do html()
    expect($list->effects['partials']['action-modals'])
        ->toContain('Błąd importu nr 1')
        ->toContain('Błąd importu nr 15');
});

it('filters orders by shop and renders support order view without customer contact data', function () {
    $admin = actingAsAdminUx();
    [$shopA, $ownerA, $locationA] = openShop('5260250274', 'Sklep Alfa');
    [$shopB, , $locationB] = openShop('7740001454', 'Sklep Beta');
    $customer = aquarist();

    $orderA = makeOrderForAdminUx($customer, $shopA->id, $locationA->id, OrderState::Confirmed, '5901234567890');
    $orderB = makeOrderForAdminUx($customer, $shopB->id, $locationB->id, OrderState::New, '5909876543210');

    $offer = Offer::create([
        'shop_id' => $shopA->id,
        'location_id' => $locationA->id,
        'area' => Area::Fauna,
        'legacy_id' => 'FN0001',
        'variant' => 'Rozmiar M',
        'variant_key' => 'rozmiar m',
        'price_grosze' => 1500,
        'valid_from' => now()->subDay(),
        'valid_to' => now()->addDays(14),
        'state' => OfferState::Published,
        'free_qty' => 10,
        'reserved_qty' => 0,
        'version' => 1,
        'terms_version' => 1,
    ]);

    OrderItem::create([
        'shop_id' => $shopA->id,
        'order_id' => $orderA->id,
        'offer_id' => $offer->id,
        'area' => Area::Fauna,
        'legacy_id' => 'FN0001',
        'name' => 'Neon Innesa',
        'variant' => 'Rozmiar M',
        'price_grosze' => 1500,
        'regular_price_grosze' => 1800,
        'terms_version' => 1,
        'qty' => 3,
    ]);

    $orderA->contact()->create([
        'nick' => 'TajnyNickKlienta999',
        'email' => 'tajny.klient.999@example.test',
        'phone' => '+48 699 888 777',
    ]);

    OrderEvent::create([
        'shop_id' => $shopA->id,
        'order_id' => $orderA->id,
        'order_version' => 1,
        'from_state' => OrderState::New,
        'to_state' => OrderState::Confirmed,
        'reason' => 'Potwierdzenie stanu magazynowego',
        'actor_id' => $ownerA->id,
        'occurred_at' => now(),
    ]);

    Livewire::test(ListOrders::class)
        ->filterTable('shop_id', $shopA)
        ->assertCanSeeTableRecords([$orderA])
        ->assertCanNotSeeTableRecords([$orderB]);

    $response = $this->actingAs($admin, 'admin')
        ->withSession([AdminLogin::VERIFIED_SECRET => hash('sha256', 'JBSWY3DPEHPK3PXP')])
        ->get("/admin/zamowienia/{$orderA->id}");
    $response->assertOk()
        ->assertSee('5901234567890')
        ->assertSee('Główna')
        ->assertSee('Poznań')
        ->assertSee('Neon Innesa (Rozmiar M)')
        ->assertSee('Potwierdzenie stanu magazynowego')
        ->assertDontSee('TajnyNickKlienta999')
        ->assertDontSee('tajny.klient.999@example.test')
        ->assertDontSee('+48 699 888 777');

    auth('admin')->logout();
    $regular = aquarist();
    $this->actingAs($regular, 'web')
        ->get("/admin/zamowienia/{$orderA->id}")
        ->assertForbidden();
});

it('searches shop applications by owner email and exposes decider details after resolution', function () {
    $admin = actingAsAdminUx();
    $owner = User::factory()->shop()->create(['email' => 'wlasciciel.sklepu.ux@example.test']);
    $other = User::factory()->shop()->create(['email' => 'inny.sklep.ux@example.test']);

    $resolved = ShopApplication::create([
        'user_id' => $owner->id,
        'company_name' => 'Akwarystyka Warta',
        'nip' => '5260250274',
        'address' => 'ul. Wodna 4, Poznań',
        'phone' => '501502503',
    ]);
    $pending = ShopApplication::create([
        'user_id' => $other->id,
        'company_name' => 'Koral i Ryba',
        'nip' => '7740001454',
        'address' => 'ul. Morska 2, Gdańsk',
        'phone' => '504505506',
    ]);

    app(ApproveShopApplication::class)->handle($admin, $resolved, 'Zweryfikowano dokumenty');
    $resolved->refresh();

    expect($resolved->decider?->is($admin))->toBeTrue();

    Livewire::test(ListShopApplications::class)
        ->searchTable('wlasciciel.sklepu.ux@example.test')
        ->assertCanSeeTableRecords([$resolved])
        ->assertCanNotSeeTableRecords([$pending])
        ->assertTableColumnStateSet('decider.name', $admin->name, $resolved);
});

it('hides deprecated settings by default and supports visibility, group and search filters', function () {
    actingAsAdminUx();

    Livewire::test(SettingsPage::class)
        ->assertDontSee('tracking.rate')
        ->assertDontSee('shops.commission.rates')
        ->filterTable('visibility', 'all')
        ->assertSee('tracking.rate')
        ->assertSee('shops.commission.rates')
        ->assertSee('(wycofane)')
        ->filterTable('visibility', 'active')
        ->filterTable('group', 'Doradca')
        ->assertSee('advisor.search.min_chars')
        ->assertDontSee('aquarium.redfield.max_input_mg_l')
        ->filterTable('group', null)
        ->searchTable('redfield')
        ->assertSee('aquarium.redfield.max_input_mg_l')
        ->assertDontSee('advisor.search.min_chars');
});

it('allows editing photo metadata and revoking verification via SavePhoto', function () {
    actingAsAdminUx();

    $record = catalogRecord(Area::Fauna, 'FN9801');
    $photo = Photo::create([
        'record_id' => $record->id,
        'url' => 'https://example.test/fish.jpg',
        'author' => 'Jan Autor',
        'licence' => 'CC-BY-4.0',
        'source_url' => 'https://example.test/source',
        'verified' => true,
        'verified_at' => now(),
    ]);

    Livewire::test(ListPhotos::class)
        ->callTableAction('edit', $photo, data: [
            'author' => 'Anna Redaktor',
            'licence' => 'CC0',
            'source_url' => 'https://example.test/updated',
            'verified' => false,
        ])
        ->assertHasNoTableActionErrors();

    $photo->refresh();
    expect($photo->verified)->toBeFalse()
        ->and($photo->verified_at)->toBeNull()
        ->and($photo->author)->toBe('Anna Redaktor')
        ->and($photo->licence)->toBe('CC0')
        ->and($photo->source_url)->toBe('https://example.test/updated');
});

it('displays Polish attribute labels in ViewEntry infolist', function () {
    actingAsAdminUx();

    $batch = Batch::query()->active()->first() ?? Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'files' => [],
        'counts' => ['flora' => 1],
        'errors' => [],
        'activated_at' => now(),
    ]);

    $record = catalogRecord(Area::Flora, 'FL9801');
    $entry = Entry::create([
        'batch_id' => $batch->id,
        'record_id' => $record->id,
        'position' => 9801,
        'name_pl' => 'Anubias niski',
        'name_latin' => 'Anubias barteri var. nana',
        'fields' => [
            'WielkośćAkwarium' => '30 l',
            'TypAkwarium' => 'Ogólne',
            'CO2' => 'Nie wymagane',
        ],
        'tokens' => [],
        'search_text' => Catalog::fold('Anubias niski Anubias barteri var. nana'),
    ]);

    Livewire::test(ViewEntry::class, ['record' => $entry->getRouteKey()])
        ->assertSee('Wielkość akwarium')
        ->assertSee('Typ akwarium')
        ->assertSee('CO₂');
});
