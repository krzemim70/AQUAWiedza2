<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Pages\LocalDemand;
use App\Filament\Shop\Pages\OfferImport;
use App\Filament\Shop\Resources\Locations\LocationResource;
use App\Filament\Shop\Resources\Locations\Pages\ListLocations;
use App\Filament\Shop\Resources\Members\MemberResource;
use App\Filament\Shop\Resources\Members\Pages\ListMembers;
use App\Filament\Shop\Resources\Offers\OfferResource;
use App\Filament\Shop\Resources\Offers\Pages\ListOffers;
use App\Filament\Shop\Resources\Orders\OrderResource;
use App\Filament\Shop\Resources\Orders\Pages\ListOrders;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Filament\Shop\Resources\Orders\Widgets\ShopOrderStatsWidget;
use App\Filament\Shop\Resources\Reviews\Pages\ListReviews;
use App\Filament\Shop\Resources\Reviews\ReviewResource;
use App\Filament\Shop\Widgets\ActivationProgress;
use App\Filament\Shop\Widgets\ShopNewOrdersWidget;
use App\Filament\Shop\Widgets\ShopOffersByAreaChart;
use App\Filament\Shop\Widgets\ShopOrdersChart;
use App\Models\User;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(fn () => app(ImportPackage::class)->handle(kbPackage()));

function makeShopOrder(
    Shop $shop,
    Location $location,
    Offer $offer,
    User $customer,
    OrderState $state = OrderState::New,
    int $totalGrosze = 2500,
    string $nick = 'KlientTestowy',
    ?string $ean13 = null,
): Order {
    $checkout = Checkout::create([
        'user_id' => $customer->id,
        'idempotency_key' => Str::random(16),
        'business_date' => now()->toDateString(),
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);

    $order = Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $customer->id,
        'state' => $state,
        'version' => 1,
        'total_grosze' => $totalGrosze,
        'payment_mode' => PaymentMode::AtPickup,
        'ean13' => $ean13,
        'decision_due_at' => $state === OrderState::New ? now()->addHours(24) : null,
        'finished_at' => $state === OrderState::PickedUp ? now() : null,
    ]);

    $order->items()->create([
        'shop_id' => $shop->id,
        'offer_id' => $offer->id,
        'area' => $offer->area,
        'legacy_id' => $offer->legacy_id,
        'name' => 'Pozycja testowa',
        'variant' => $offer->variant,
        'price_grosze' => $totalGrosze,
        'regular_price_grosze' => $totalGrosze,
        'terms_version' => $offer->terms_version,
        'qty' => 1,
    ]);

    $order->contact()->create([
        'nick' => $nick,
        'email' => $customer->email,
        'phone' => '500100200',
    ]);

    return $order;
}

it('configures 3 navigation groups and tenant-scoped badges in the shop panel', function () {
    [$shopA, $ownerA, $locA] = openShop();
    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Sklep B');
    [$id1, $id2] = faunaIds(2);

    $offerA = publishedOffer($ownerA, $shopA, $locA, $id1, 5);
    $offerB = publishedOffer($ownerB, $shopB, $locB, $id2, 5);
    $customer = aquarist();

    makeShopOrder($shopA, $locA, $offerA, $customer, OrderState::New);
    makeShopOrder($shopA, $locA, $offerA, $customer, OrderState::PickedUp);
    makeShopOrder($shopB, $locB, $offerB, $customer, OrderState::New);
    makeShopOrder($shopB, $locB, $offerB, $customer, OrderState::New);

    $withoutCity = app(SaveLocation::class)->handle($ownerA, $shopA, new LocationData('Bez miasta', 'Ul. Polna 1', 'Poznań'));
    $withoutCity->forceFill(['city' => ''])->save();
    $staffA = staffOf($shopA, $ownerA);

    inShopPanel($shopA, $ownerA);

    expect(OrderResource::getNavigationGroup())->toBe('Sprzedaż')
        ->and(OfferResource::getNavigationGroup())->toBe('Sprzedaż')
        ->and(OfferImport::getNavigationGroup())->toBe('Sprzedaż')
        ->and(OfferImport::getNavigationParentItem())->toBe('Oferty')
        ->and(LocalDemand::getNavigationGroup())->toBe('Analizy i opinie')
        ->and(ReviewResource::getNavigationGroup())->toBe('Analizy i opinie')
        ->and(LocationResource::getNavigationGroup())->toBe('Sklep')
        ->and(MemberResource::getNavigationGroup())->toBe('Sklep');

    expect(OrderResource::getNavigationBadge())->toBe('1')
        ->and(OrderResource::getNavigationBadgeColor())->toBe('warning')
        ->and(OfferResource::getNavigationBadge())->toBe('1')
        ->and(OfferResource::getNavigationBadgeColor())->toBe('gray')
        ->and(LocationResource::getNavigationBadge())->toBe('1')
        ->and(LocationResource::getNavigationBadgeColor())->toBe('danger');

    // Pracownik nie widzi licznika placówek bez miasta (tylko właściciel)
    inShopPanel($shopA, $staffA);
    expect(LocationResource::getNavigationBadge())->toBeNull();
});

it('renders dashboard stat cards with 3-review threshold, charts and new orders table isolated to current tenant', function () {
    shopSetting(SettingKey::ShopReviews, ['window_days' => 30, 'min_to_show' => 3, 'max_length' => 500]);
    [$shopA, $ownerA, $locA] = openShop();
    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Sklep B');
    [$id1, $id2] = faunaIds(2);

    $offerFaunaA = publishedOffer($ownerA, $shopA, $locA, $id1, 5);
    app(SaveOffer::class)->handle(
        $ownerA,
        $shopA,
        new OfferData($locA->id, Area::Flora, 'FL0001', 'Koszyk', 1200, now()->subHour(), now()->addDays(30), 4),
    );
    $offerB = publishedOffer($ownerB, $shopB, $locB, $id2, 5);

    $customer1 = aquarist();
    $customer2 = aquarist();
    $customer3 = aquarist();
    $customer4 = aquarist();

    $newOrderA = makeShopOrder($shopA, $locA, $offerFaunaA, $customer1, OrderState::New, 3400, 'KlientSklepuA');
    $pickedOrderA = makeShopOrder($shopA, $locA, $offerFaunaA, $customer2, OrderState::PickedUp, 1800, 'OdebralA');
    $orderA3 = makeShopOrder($shopA, $locA, $offerFaunaA, $customer3, OrderState::PickedUp, 1500, 'TrzeciA');
    $orderA4 = makeShopOrder($shopA, $locA, $offerFaunaA, $customer4, OrderState::PickedUp, 1200, 'CzwartyA');
    $newOrderB = makeShopOrder($shopB, $locB, $offerB, $customer1, OrderState::New, 9900, 'KlientSklepuB');
    $orderB2 = makeShopOrder($shopB, $locB, $offerB, $customer2, OrderState::PickedUp, 2000, 'KlientB2');
    $orderB3 = makeShopOrder($shopB, $locB, $offerB, $customer3, OrderState::PickedUp, 2000, 'KlientB3');

    // Poniżej progu 3 opinii dla sklepu A (tylko 2 widoczne opinie: 5 i 4 -> brak średniej 4,5)
    Review::create(['shop_id' => $shopA->id, 'order_id' => $pickedOrderA->id, 'customer_id' => $customer2->id, 'rating' => 5, 'comment' => 'Super']);
    Review::create(['shop_id' => $shopA->id, 'order_id' => $orderA3->id, 'customer_id' => $customer3->id, 'rating' => 4, 'comment' => 'Ok']);
    // Ukryta opinia nie liczy się do progu
    Review::create(['shop_id' => $shopA->id, 'order_id' => $newOrderA->id, 'customer_id' => $customer1->id, 'rating' => 1, 'comment' => 'Spam', 'hidden_reason' => 'spam']);

    // Sklep B ma swoje 3 opinie
    Review::create(['shop_id' => $shopB->id, 'order_id' => $newOrderB->id, 'customer_id' => $customer1->id, 'rating' => 2]);
    Review::create(['shop_id' => $shopB->id, 'order_id' => $orderB2->id, 'customer_id' => $customer2->id, 'rating' => 2]);
    Review::create(['shop_id' => $shopB->id, 'order_id' => $orderB3->id, 'customer_id' => $customer3->id, 'rating' => 2]);

    inShopPanel($shopA, $ownerA);

    $this->get("/panel-sklepu/{$shopA->id}")
        ->assertOk()
        ->assertSee('Status sklepu')
        ->assertSee('Nowe zamówienia')
        ->assertSee('Sprzedaż (30 dni)')
        ->assertSee('Ocena sklepu')
        ->assertSee('Poniżej progu')
        ->assertSee('Średnia widoczna od 3 opinii')
        ->assertDontSee('4,5 / 5')
        ->assertSee('KlientSklepuA')
        ->assertDontSee('KlientSklepuB');

    // Po dodaniu 3. widocznej opinii średnia (5 + 4 + 3) / 3 = 4,0 pojawia się na karcie
    Review::create(['shop_id' => $shopA->id, 'order_id' => $orderA4->id, 'customer_id' => $customer4->id, 'rating' => 3, 'comment' => 'W porządku']);

    Livewire::test(ActivationProgress::class)
        ->assertSee('4,0 / 5')
        ->assertSee('Widoczne opinie: 3');

    // Wykres zamówień liczy wyłącznie zamówienia bieżącego sklepu (4 dla sklepu A, 3 odebrane dla A; bez sklepu B)
    $ordersChart = Livewire::test(ShopOrdersChart::class)->assertOk();
    $ordersData = (fn (): array => $this->getCachedData())->call($ordersChart->instance());
    expect(array_sum($ordersData['datasets'][0]['data']))->toBe(4)
        ->and(array_sum($ordersData['datasets'][1]['data']))->toBe(3);

    // Wykres ofert wg obszarów liczy wyłącznie opublikowane oferty bieżącego sklepu (1 Fauna dla A; szkic Flora nie wlicza się do opublikowanych; oferta B pominięta)
    $areasChart = Livewire::test(ShopOffersByAreaChart::class)->assertOk();
    $areasData = (fn (): array => $this->getCachedData())->call($areasChart->instance());
    expect($areasData['datasets'][0]['data'])->toBe([1, 0, 0, 0, 0]);

    // Tabela nowych zamówień pokazuje wyłącznie nowe zamówienia bieżącego sklepu
    $newOrdersWidget = Livewire::test(ShopNewOrdersWidget::class)
        ->assertCanSeeTableRecords([$newOrderA])
        ->assertCanNotSeeTableRecords([$pickedOrderA, $newOrderB]);

    $defaultColumns = collect($newOrdersWidget->instance()->getTable()->getColumns())
        ->filter(fn (Column $col): bool => ! $col->isToggledHiddenByDefault())
        ->all();
    expect(count($defaultColumns))->toBeLessThanOrEqual(4);
});

it('provides tabs, action group, toggleable columns, summarizers, 2/3+1/3 view and tenant-scoped global search for shop orders', function () {
    [$shopA, $ownerA, $locA] = openShop();
    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Sklep B');
    [$id1, $id2] = faunaIds(2);

    $offerA = publishedOffer($ownerA, $shopA, $locA, $id1, 5);
    $offerB = publishedOffer($ownerB, $shopB, $locB, $id2, 5);
    $customer = aquarist();

    $newA = makeShopOrder($shopA, $locA, $offerA, $customer, OrderState::New, 2100, 'NowyA', '5901111111111');
    $readyA = makeShopOrder($shopA, $locA, $offerA, $customer, OrderState::Ready, 3200, 'GotowyA', '5902222222222');
    $pickedA = makeShopOrder($shopA, $locA, $offerA, $customer, OrderState::PickedUp, 4300, 'OdebranyA', '5903333333333');
    $closedA = makeShopOrder($shopA, $locA, $offerA, $customer, OrderState::Closed, 1000, 'ZamknietyA', '5904444444444');
    $orderB = makeShopOrder($shopB, $locB, $offerB, $customer, OrderState::New, 5500, 'InnySklep', '5909999999999');

    inShopPanel($shopA, $ownerA);

    Livewire::test(ShopOrderStatsWidget::class)
        ->assertSee('Nowe zamówienia')
        ->assertSee('W realizacji')
        ->assertSee('Wartość zamówień (30 dni)');

    $list = Livewire::test(ListOrders::class)
        ->assertCanSeeTableRecords([$newA, $readyA, $pickedA, $closedA])
        ->assertCanNotSeeTableRecords([$orderB]);

    expect(array_keys($list->instance()->getTabs()))->toBe(['all', 'new', 'in_progress', 'picked_up', 'closed_or_rejected'])
        ->and(count($list->instance()->getTable()->getGroups()))->toBe(2)
        ->and(collect($list->instance()->getTable()->getRecordActions())->contains(fn ($a): bool => $a instanceof ActionGroup))->toBeTrue();

    $defaultVisible = collect($list->instance()->getTable()->getColumns())
        ->filter(fn (Column $col): bool => ! $col->isToggledHiddenByDefault())
        ->keys()
        ->all();
    expect(count($defaultVisible))->toBeLessThanOrEqual(4)
        ->and($defaultVisible)->not->toContain('ean13');

    $list->assertTableColumnExists('ean13')
        ->assertCanNotRenderTableColumn('ean13');
    expect($list->instance()->isTableColumnToggledHidden('ean13'))->toBeTrue();

    showAllTableColumns($list);

    expect($list->instance()->isTableColumnToggledHidden('ean13'))->toBeFalse();
    $list->assertCanRenderTableColumn('ean13');

    $list->set('activeTab', 'new')
        ->assertCanSeeTableRecords([$newA])
        ->assertCanNotSeeTableRecords([$readyA, $pickedA, $closedA]);

    $list->set('activeTab', 'in_progress')
        ->assertCanSeeTableRecords([$readyA])
        ->assertCanNotSeeTableRecords([$newA, $pickedA, $closedA]);

    $list->set('activeTab', 'picked_up')
        ->assertCanSeeTableRecords([$pickedA])
        ->assertCanNotSeeTableRecords([$newA, $readyA, $closedA]);

    $list->set('activeTab', 'closed_or_rejected')
        ->assertCanSeeTableRecords([$closedA])
        ->assertCanNotSeeTableRecords([$newA, $readyA, $pickedA]);

    // Układ 2/3 + 1/3 w ViewOrder i izolacja tenanta
    /** @var ViewOrder $viewOrder */
    $viewOrder = Livewire::test(ViewOrder::class, ['record' => $newA->getKey()])->instance();
    $schema = OrderResource::infolist(Schema::make($viewOrder));
    /** @var Grid $rootGrid */
    $rootGrid = $schema->getComponents()[0];
    expect($rootGrid->getColumns())->toMatchArray(['default' => 1, 'lg' => 3]);
    $rootChildren = $rootGrid->getChildSchema()->getComponents();
    expect($rootChildren[0])->toBeInstanceOf(Grid::class)
        ->and($rootChildren[0]->getColumnSpan())->toMatchArray(['default' => 1, 'lg' => 2])
        ->and($rootChildren[1])->toBeInstanceOf(Section::class)
        ->and($rootChildren[1]->getColumnSpan())->toMatchArray(['default' => 1, 'lg' => 1]);

    $this->actingAs($ownerA)->get(OrderResource::getUrl('view', ['record' => $newA]))
        ->assertOk()
        ->assertSee('Status i terminy')
        ->assertSee('Pozycje')
        ->assertSee('Historia zdarzeń');

    Livewire::test(ViewOrder::class, ['record' => $newA->getKey()])
        ->assertOk()
        ->assertSee('Status i terminy')
        ->assertSee('Pozycje');

    $this->actingAs($ownerA)->get("/panel-sklepu/{$shopA->id}/zamowienia/{$orderB->id}")
        ->assertNotFound();

    // Globalne wyszukiwanie ograniczone do tenanta
    $results = OrderResource::getGlobalSearchResults('5901111111111');
    expect($results)->toHaveCount(1)
        ->and($results->first()?->url)->toBe(OrderResource::getUrl('view', ['record' => $newA]))
        ->and(OrderResource::getGlobalSearchResults('5909999999999'))->toBeEmpty();
});

it('provides tabs, action group, toggleable columns, bulk publish/withdraw and tenant-scoped global search for shop offers', function () {
    [$shopA, $ownerA, $locA] = openShop();
    [$shopB, $ownerB, $locB] = openShop('7740001454', 'Sklep B');
    [$id1, $id2, $id3] = faunaIds(3);

    $draft1 = draftOffer($ownerA, $shopA, $locA, $id1, 4);
    $draft2 = app(SaveOffer::class)->handle(
        $ownerA,
        $shopA,
        new OfferData($locA->id, Area::Fauna, $id2, 'WariantXXL', 1900, now()->subHour(), now()->addDays(30), 0),
    );
    $promoOffer = publishedOffer($ownerA, $shopA, $locA, $id3, 6);
    $promoOffer->forceFill([
        'promo_price_grosze' => 1200,
        'promo_from' => now()->subHour(),
        'promo_to' => now()->addDays(5),
    ])->save();

    $offerB = publishedOffer($ownerB, $shopB, $locB, $id1, 5);
    $offerB->forceFill(['variant' => 'TylkoSklepB'])->save();

    inShopPanel($shopA, $ownerA);

    $list = Livewire::test(ListOffers::class)
        ->assertCanSeeTableRecords([$draft1, $draft2, $promoOffer])
        ->assertCanNotSeeTableRecords([$offerB]);

    expect(array_keys($list->instance()->getTabs()))->toBe(['all', 'published', 'in_promo', 'out_of_stock', 'drafts_withdrawn'])
        ->and(collect($list->instance()->getTable()->getRecordActions())->contains(fn ($a): bool => $a instanceof ActionGroup))->toBeTrue();

    $defaultVisible = collect($list->instance()->getTable()->getColumns())
        ->filter(fn (Column $col): bool => ! $col->isToggledHiddenByDefault())
        ->keys()
        ->all();
    expect(count($defaultVisible))->toBeLessThanOrEqual(4)
        ->and($defaultVisible)->not->toContain('legacy_id');

    $list->assertTableColumnExists('legacy_id')
        ->assertCanNotRenderTableColumn('legacy_id');
    expect($list->instance()->isTableColumnToggledHidden('legacy_id'))->toBeTrue();

    showAllTableColumns($list);

    expect($list->instance()->isTableColumnToggledHidden('legacy_id'))->toBeFalse();
    $list->assertCanRenderTableColumn('legacy_id');

    $list->set('activeTab', 'published')
        ->assertCanSeeTableRecords([$promoOffer])
        ->assertCanNotSeeTableRecords([$draft1, $draft2]);

    $list->set('activeTab', 'in_promo')
        ->assertCanSeeTableRecords([$promoOffer])
        ->assertCanNotSeeTableRecords([$draft1, $draft2]);

    $list->set('activeTab', 'out_of_stock')
        ->assertCanSeeTableRecords([$draft2])
        ->assertCanNotSeeTableRecords([$draft1, $promoOffer]);

    $list->set('activeTab', 'drafts_withdrawn')
        ->assertCanSeeTableRecords([$draft1, $draft2])
        ->assertCanNotSeeTableRecords([$promoOffer]);

    // Grupowe publikowanie i wycofywanie przez PublishOffer / WithdrawOffer
    $list->set('activeTab', 'all')
        ->callTableBulkAction('publishSelected', [$draft1, $draft2]);

    expect($draft1->refresh()->state)->toBe(OfferState::Published)
        ->and($draft2->refresh()->state)->toBe(OfferState::Published);

    $list->callTableBulkAction('withdrawSelected', [$draft1]);
    expect($draft1->refresh()->state)->toBe(OfferState::Withdrawn);

    // Globalne wyszukiwanie dla zasobu z jedną stroną index zwraca URL z parametrem ?search= i respektuje tenanta
    $results = OfferResource::getGlobalSearchResults('WariantXXL');
    expect($results)->toHaveCount(1)
        ->and($results->first()?->url)->toBe(OfferResource::getUrl('index', ['search' => $draft2->legacy_id]))
        ->and(OfferResource::getGlobalSearchResults('TylkoSklepB'))->toBeEmpty();
});

it('limits default visible columns to at most 4 in locations, members and reviews tables', function () {
    [$shop, $owner] = openShop();
    inShopPanel($shop, $owner);

    foreach ([ListLocations::class, ListMembers::class, ListReviews::class] as $pageClass) {
        $component = Livewire::test($pageClass);
        $defaultVisible = collect($component->instance()->getTable()->getColumns())
            ->filter(fn (Column $col): bool => ! $col->isToggledHiddenByDefault())
            ->all();

        expect(count($defaultVisible))->toBeLessThanOrEqual(4);
    }
});
