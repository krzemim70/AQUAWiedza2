<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\DeliveryAddressData;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Filament\Shop\Resources\Locations\Pages\ListLocations;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
});

function makeDeliveryLocality(string $name, string $voivodeship, float $lat, float $lon, ?string $commune = null): DeliveryLocality
{
    return DeliveryLocality::create([
        'name' => $name,
        'commune' => $commune,
        'voivodeship' => $voivodeship,
        'latitude' => $lat,
        'longitude' => $lon,
    ]);
}

function configureLocationDelivery(
    User $owner,
    Shop $shop,
    Location $location,
    bool $enabled = true,
    ?float $lat = 52.406374,
    ?float $lon = 16.925168,
    ?int $radiusKm = 15,
    int $feeGrosze = 1900,
    ?int $freeFromGrosze = 10000,
): Location {
    return app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: $location->name,
        address: $location->address,
        city: $location->city,
        phone: $location->phone,
        openingHours: $location->opening_hours,
        active: $location->active,
        latitude: $lat,
        longitude: $lon,
        deliveryEnabled: $enabled,
        deliveryRadiusKm: $radiusKm,
        deliveryFeeGrosze: $feeGrosze,
        deliveryFreeFromGrosze: $freeFromGrosze,
        postalCode: $location->postal_code ?? '61-001',
    ), $location);
}

it('allows delivery within radius, computes fee and free threshold, saves address snapshot and includes it in notification and online payment', function () {
    Notification::fake();

    [$shop, $owner, $location] = openShop();
    $location = configureLocationDelivery($owner, $shop, $location, enabled: true, lat: 52.406374, lon: 16.925168, radiusKm: 15, feeGrosze: 1900, freeFromGrosze: 5000);
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], qty: 10); // 1500 gr za sztukę

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'fake_merchant_delivery_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $swarzedz = makeDeliveryLocality('Swarzędz', 'wielkopolskie', 52.411900, 17.078900, 'Swarzędz');
    $customer = aquarist();

    // 2 szt. * 15 zł = 30 zł (< 50 zł progu darmowego dowozu) => opłata 19 zł, suma 49 zł
    app(ChangeCart::class)->handle($customer, $offer->id, 2);
    $orders = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'delivery-within-radius-001',
        phone: '+48 600 100 200',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Poznańska 12/4', '62-020')],
    );

    expect($orders)->toHaveCount(1);
    $order = $orders[0]->fresh(['contact']);

    expect($order->fulfilment_method)->toBe(FulfilmentMethod::Delivery)
        ->and($order->payment_mode)->toBe(PaymentMode::Online)
        ->and($order->delivery_fee_grosze)->toBe(1900)
        ->and($order->total_grosze)->toBe(4900)
        ->and($order->contact->delivery_locality_id)->toBe($swarzedz->id)
        ->and($order->contact->delivery_street)->toBe('ul. Poznańska 12/4')
        ->and($order->contact->delivery_postal_code)->toBe('62-020')
        ->and($order->contact->delivery_locality_name)->toBe('Swarzędz')
        ->and($order->contact->delivery_distance_km)->toBeGreaterThan(9.0)->toBeLessThan(12.0);

    Notification::assertSentTo($owner, OrderNotice::class, function (OrderNotice $notice) use ($owner): bool {
        $mail = $notice->toMail($owner);
        $text = implode(' ', $mail->introLines);

        return $notice->kind === 'submitted'
            && str_contains($text, 'Dowóz lokalny')
            && str_contains($text, 'ul. Poznańska 12/4, 62-020 Swarzędz');
    });

    // Zatwierdzenie i płatność online: intencja obejmuje towar + opłatę za dowóz (4900 gr)
    $confirmed = app(ApproveOrder::class)->handle($owner, $order);
    expect($confirmed->state)->toBe(OrderState::Confirmed);

    $intent = app(CreatePaymentIntent::class)->handle($customer, [$confirmed], 'pay-delivery-order-001');
    expect($intent->amount_grosze)->toBe(4900)
        ->and($intent->allocations()->firstOrFail()->gross_grosze)->toBe(4900);

    // 4 szt. * 15 zł = 60 zł (>= 50 zł progu darmowego dowozu) => darmowy dowóz (0 gr), suma 60 zł
    app(ChangeCart::class)->handle($customer, $offer->id, 4);
    $freeOrders = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'delivery-free-threshold-002',
        phone: '+48 600 100 200',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Rynek 1', '62-020')],
    );

    expect($freeOrders[0]->delivery_fee_grosze)->toBe(0)
        ->and($freeOrders[0]->total_grosze)->toBe(6000);
});

it('rejects delivery outside the location radius with an exact distance message', function () {
    [$shop, $owner, $location] = openShop();
    $location = configureLocationDelivery($owner, $shop, $location, enabled: true, lat: 52.406374, lon: 16.925168, radiusKm: 15, feeGrosze: 1500, freeFromGrosze: null);
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], qty: 5);

    // Gniezno ok. 47 km od Poznania
    $gniezno = makeDeliveryLocality('Gniezno', 'wielkopolskie', 52.534900, 17.582700, 'Gniezno');
    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 1);

    try {
        app(SubmitCart::class)->handle(
            user: $customer,
            idempotencyKey: 'delivery-out-of-range-001',
            phone: '600100200',
            livingNoticeAccepted: true,
            paymentModesByShop: [$shop->id => PaymentMode::Online->value],
            fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
            deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($gniezno->id, 'ul. Chrobrego 5', '62-200')],
        );
        $this->fail('Oczekiwano odrzucenia miejscowości poza promieniem dowozu.');
    } catch (ValidationException $e) {
        $messages = $e->errors()["delivery_addresses.{$shop->id}.locality_id"] ?? [];
        expect($messages)->not->toBeEmpty()
            ->and($messages[0])->toContain('Ta placówka dowozi do 15 km. Twoja miejscowość jest w odległości');
    }

    expect(Order::count())->toBe(0);
});

it('rejects delivery method when location does not offer delivery', function () {
    [$shop, $owner, $location] = openShop();
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], qty: 5);
    $swarzedz = makeDeliveryLocality('Swarzędz', 'wielkopolskie', 52.411900, 17.078900, 'Swarzędz');
    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 1);

    expect(fn () => app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'delivery-disabled-location-001',
        phone: '600100200',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Polna 3', '62-020')],
    ))->toThrow(ValidationException::class);

    // Nawet gdy flaga delivery_enabled byłaby zapisana ręcznie bez współrzędnych, serwer odrzuca dowóz
    $location->forceFill(['delivery_enabled' => true, 'latitude' => null, 'longitude' => null, 'delivery_radius_km' => 10])->save();
    expect($location->fresh()->offersDelivery())->toBeFalse();

    expect(fn () => app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'delivery-missing-coords-002',
        phone: '600100200',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Polna 3', '62-020')],
    ))->toThrow(ValidationException::class);
});

it('forces online payment for delivery and rejects payment at pickup, while keeping pickup unchanged', function () {
    [$shop, $owner, $location] = openShop();
    $location = configureLocationDelivery($owner, $shop, $location, enabled: true, lat: 52.406374, lon: 16.925168, radiusKm: 15, feeGrosze: 1000, freeFromGrosze: null);
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], qty: 10);
    $swarzedz = makeDeliveryLocality('Swarzędz', 'wielkopolskie', 52.411900, 17.078900, 'Swarzędz');
    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 1);

    // Próba wysłania dowozu z płatnością przy odbiorze musi zostać odrzucona przez serwer
    expect(fn () => app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'delivery-at-pickup-rejected',
        phone: '600100200',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::AtPickup->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Wiosenna 7', '62-020')],
    ))->toThrow(ValidationException::class);

    // Dowóz bez jawnego trybu płatności automatycznie wymusza PaymentMode::Online
    $deliveryOrders = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'delivery-forces-online-001',
        phone: '600100200',
        livingNoticeAccepted: true,
        paymentModesByShop: [],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Wiosenna 7', '62-020')],
    );

    expect($deliveryOrders[0]->fulfilment_method)->toBe(FulfilmentMethod::Delivery)
        ->and($deliveryOrders[0]->payment_mode)->toBe(PaymentMode::Online);

    // Odbiór osobisty działa bez zmian (AtPickup, opłata za dowóz = 0)
    app(ChangeCart::class)->handle($customer, $offer->id, 1);
    $pickupOrders = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'pickup-unchanged-002',
        phone: '600100200',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::AtPickup->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Pickup->value],
    );

    expect($pickupOrders[0]->fulfilment_method)->toBe(FulfilmentMethod::Pickup)
        ->and($pickupOrders[0]->payment_mode)->toBe(PaymentMode::AtPickup)
        ->and($pickupOrders[0]->delivery_fee_grosze)->toBe(0);
});

it('validates delivery address fields and cart endpoints server-side', function () {
    [$shop, $owner, $location] = openShop();
    $location = configureLocationDelivery($owner, $shop, $location, enabled: true, lat: 52.406374, lon: 16.925168, radiusKm: 15, feeGrosze: 1500, freeFromGrosze: 10000);
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], qty: 5);
    $swarzedz = makeDeliveryLocality('Swarzędz', 'wielkopolskie', 52.411900, 17.078900, 'Swarzędz');
    $krakow = makeDeliveryLocality('Kraków', 'małopolskie', 50.064650, 19.944980, 'Kraków');

    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 1);

    // Koszyk pokazuje opcję dowozu, opłatę i próg darmowego dowozu
    $this->actingAs($customer)
        ->get(route('cart.show'))
        ->assertOk()
        ->assertSee("Dowóz lokalny do 15\u{00A0}km od Poznań")
        ->assertSee("15,00\u{00A0}zł")
        ->assertSee("100,00\u{00A0}zł");

    // Wyszukiwarka miejscowości zwraca odległość i komunikat dla miejscowości poza promieniem
    $this->actingAs($customer)
        ->getJson(route('cart.localities', ['q' => 'Swarz', 'location_id' => $location->id]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $swarzedz->id)
        ->assertJsonPath('data.0.within_radius', true);

    $this->actingAs($customer)
        ->getJson(route('cart.localities', ['q' => 'Krak', 'location_id' => $location->id]))
        ->assertOk()
        ->assertJsonPath('data.0.id', $krakow->id)
        ->assertJsonPath('data.0.within_radius', false);

    // POST /koszyk/wyslij z niepoprawnym kodem pocztowym i brakiem ulicy zostaje odrzucony przez serwer
    $this->actingAs($customer)
        ->post(route('cart.submit'), [
            'key' => 'http-invalid-delivery-001',
            'phone' => '600100200',
            'living_notice' => '1',
            'fulfilment_methods' => [$shop->id => 'delivery'],
            'payment_modes' => [$shop->id => 'online'],
            'delivery_addresses' => [
                $shop->id => [
                    'locality_id' => $swarzedz->id,
                    'street' => '',
                    'postal_code' => '62020',
                ],
            ],
        ])
        ->assertSessionHasErrors([
            "delivery_addresses.{$shop->id}.street",
            "delivery_addresses.{$shop->id}.postal_code",
        ]);
});

it('includes delivering locations in PublicOffers city filter without breaking direct city filter and shows delivery label', function () {
    $id = faunaIds(1)[0];

    // Sklep 1: Poznań, dowozi w promieniu 15 km (obejmuje Swarzędz ~10,4 km)
    [$shopDelivery, $owner1, $locDelivery] = openShop('5260250274', 'Aqua Poznań Dowóz');
    $locDelivery = configureLocationDelivery($owner1, $shopDelivery, $locDelivery, enabled: true, lat: 52.406374, lon: 16.925168, radiusKm: 15, feeGrosze: 1500, freeFromGrosze: null);

    // Sklep 2: Poznań, bez dowozu
    [$shopPickupOnly, $owner2, $locPickupOnly] = openShop('7740001454', 'Aqua Poznań Odbiór');

    // Sklep 3: bezpośrednio w Swarzędzu, bez dowozu
    [$shopLocal, $owner3, $locLocal] = openShop('5252344078', 'Aqua Swarzędz');
    $locLocal = app(SaveLocation::class)->handle($owner3, $shopLocal, new LocationData('Swarzędz Centrum', 'Rynek 2', 'Swarzędz', latitude: 52.4119, longitude: 17.0789, postalCode: '62-020'), $locLocal);

    // Sklep 4: Kraków, dowozi 20 km (za daleko od Swarzędza)
    [$shopFar, $owner4, $locFar] = openShop('5213017228', 'Aqua Kraków');
    $locFar = app(SaveLocation::class)->handle($owner4, $shopFar, new LocationData(
        name: 'Kraków Główna',
        address: 'Floriańska 1',
        city: 'Kraków',
        latitude: 50.064650,
        longitude: 19.944980,
        deliveryEnabled: true,
        deliveryRadiusKm: 20,
        postalCode: '31-019',
    ), $locFar);

    $offerDelivery = publishedOffer($owner1, $shopDelivery, $locDelivery, $id, qty: 5);
    $offerPickupOnly = publishedOffer($owner2, $shopPickupOnly, $locPickupOnly, $id, qty: 5);
    $offerLocal = publishedOffer($owner3, $shopLocal, $locLocal, $id, qty: 5);
    $offerFar = publishedOffer($owner4, $shopFar, $locFar, $id, qty: 5);

    Carbon::setTestNow(now()->addDays(2));

    try {
        app(SetOfferPromotion::class)->handle($owner1, $offerDelivery, 1200, now(), now()->addDays(5));
        app(SetOfferPromotion::class)->handle($owner2, $offerPickupOnly, 1200, now(), now()->addDays(5));
        app(SetOfferPromotion::class)->handle($owner3, $offerLocal, 1200, now(), now()->addDays(5));
        app(SetOfferPromotion::class)->handle($owner4, $offerFar, 1200, now(), now()->addDays(5));

        makeDeliveryLocality('Swarzędz', 'wielkopolskie', 52.411900, 17.078900, 'Swarzędz');

        $publicOffers = app(PublicOffers::class);

        // Filtr forRecords('Swarzędz'): obejmuje sklep lokalny w Swarzędzu ORAZ sklep z Poznania dowożący do Swarzędza
        $bySwarzedz = $publicOffers->forRecords(Area::Fauna, [$id], 'Swarzędz')[$id] ?? [];
        $shopIdsSwarzedz = array_map(static fn ($o): int => $o->shopId, $bySwarzedz);
        expect($shopIdsSwarzedz)->toContain($shopDelivery->id, $shopLocal->id)
            ->not->toContain($shopPickupOnly->id, $shopFar->id);

        // Filtr promoted('Swarzędz') tak samo
        $promotedSwarzedz = $publicOffers->promoted('Swarzędz');
        $promotedShopIds = array_map(static fn ($c): int => $c->offer->shopId, $promotedSwarzedz);
        expect($promotedShopIds)->toContain($shopDelivery->id, $shopLocal->id)
            ->not->toContain($shopPickupOnly->id, $shopFar->id);

        // Obecny filtr po mieście placówki (Poznań) działa bez zmian: obejmuje obie placówki w Poznaniu
        $byPoznan = $publicOffers->forRecords(Area::Fauna, [$id], 'Poznań')[$id] ?? [];
        $shopIdsPoznan = array_map(static fn ($o): int => $o->shopId, $byPoznan);
        expect($shopIdsPoznan)->toContain($shopDelivery->id, $shopPickupOnly->id)
            ->not->toContain($shopFar->id);

        // Prezentacja oferty na karcie katalogu pokazuje dopisek „Dowóz do N km od <miasto>”
        $this->get(route('catalog.show', ['fauna', $id]))
            ->assertOk()
            ->assertSee('Dowóz do 15 km od Poznań');
    } finally {
        Carbon::setTestNow();
    }
});

it('edits location delivery fields and views delivery details on order in the shop tenant panel', function () {
    [$shop, $owner, $location] = openShop();
    [$otherShop, $otherOwner, $otherLocation] = openShop('7740001454', 'Inny Sklep');
    inShopPanel($shop, $owner);

    // Włączenie dowozu bez współrzędnych zostaje odrzucone
    Livewire::test(ListLocations::class)
        ->callTableAction('edit', $location, [
            'name' => $location->name,
            'address' => $location->address,
            'postal_code' => $location->postal_code,
            'city' => $location->city,
            'active' => true,
            'delivery_enabled' => true,
            'coordinates' => '',
            'delivery_radius_km' => 15,
            'delivery_fee' => '15.00',
        ])
        ->assertHasTableActionErrors(['coordinates']);

    // Poprawna edycja pól dowozu placówki w panelu sklepu (tenant)
    Livewire::test(ListLocations::class)
        ->callTableAction('edit', $location, [
            'name' => 'Główna Poznań',
            'address' => 'Rynek 1',
            'postal_code' => '61-001',
            'city' => 'Poznań',
            'active' => true,
            'delivery_enabled' => true,
            'coordinates' => '52.406374, 16.925168',
            'delivery_radius_km' => 20,
            'delivery_fee' => '18.50',
            'delivery_free_from' => '150.00',
        ])
        ->assertHasNoTableActionErrors();

    $location->refresh();
    expect($location->delivery_enabled)->toBeTrue()
        ->and($location->latitude)->toBe(52.406374)
        ->and($location->longitude)->toBe(16.925168)
        ->and($location->delivery_radius_km)->toBe(20)
        ->and($location->delivery_fee_grosze)->toBe(1850)
        ->and($location->delivery_free_from_grosze)->toBe(15000)
        ->and($location->offersDelivery())->toBeTrue();

    // Izolacja tenanta: placówka innego sklepu nie jest widoczna
    Livewire::test(ListLocations::class)
        ->assertCanSeeTableRecords([$location])
        ->assertCanNotSeeTableRecords([$otherLocation]);

    // Zamówienie z dowozem widoczne w panelu sklepu z metodą realizacji, adresem i odległością
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], qty: 5);
    $swarzedz = makeDeliveryLocality('Swarzędz', 'wielkopolskie', 52.411900, 17.078900, 'Swarzędz');
    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 2);

    $orders = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: 'panel-view-delivery-order-001',
        phone: '600200300',
        livingNoticeAccepted: true,
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Delivery->value],
        deliveryAddressesByShop: [$shop->id => new DeliveryAddressData($swarzedz->id, 'ul. Kórnicka 8', '62-020')],
    );

    inShopPanel($shop, $owner);
    Livewire::test(ViewOrder::class, ['record' => $orders[0]->getRouteKey()])
        ->assertOk()
        ->assertSee('Dowóz lokalny')
        ->assertSee('ul. Kórnicka 8, 62-020 Swarzędz')
        ->assertSee('18,50 zł');
});
