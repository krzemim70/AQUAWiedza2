<?php

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\DeleteShippingMethod;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Actions\ShipOrder;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\ShipOrderData;
use App\Domain\Shops\Data\ShippingAddressData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Reservation;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Filament\Shop\Resources\Orders\Pages\ViewOrder;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function createShippingCatalogBatch(): Batch
{
    return Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'checksum' => bin2hex(random_bytes(8)),
        'files' => [],
        'counts' => [],
        'errors' => [],
        'activated_at' => now()->subDay(),
    ]);
}

function addShippingCatalogItem(Batch $batch, Area $area, string $legacyId, string $name, int $position = 1): Entry
{
    $record = catalogRecord($area, $legacyId);
    $isLiving = in_array($area, [Area::Fauna, Area::Flora], true);

    return Entry::create([
        'batch_id' => $batch->id,
        'record_id' => $record->id,
        'position' => $position,
        'name_pl' => $isLiving ? $name : null,
        'name_latin' => null,
        'product_name' => $isLiving ? null : $name,
        'fields' => [],
        'tokens' => [],
        'search_text' => Catalog::fold($name.' '.$legacyId),
    ]);
}

function createPublishedShippingOffer(
    User $owner,
    Shop $shop,
    Location $location,
    Area $area,
    string $legacyId,
    int $priceGrosze,
    ?bool $shippable = null,
    int $qty = 10,
    ?int $promoPriceGrosze = null,
): Offer {
    $offer = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData(
            locationId: $location->id,
            area: $area,
            legacyId: $legacyId,
            variant: '',
            priceGrosze: $priceGrosze,
            validFrom: now()->subDays(5),
            validTo: now()->addDays(30),
            freeQty: $qty,
            shippable: $shippable,
            updateShippable: $shippable !== null,
        ),
    );

    $offer = app(PublishOffer::class)->handle($owner, $offer);

    if ($promoPriceGrosze !== null) {
        DB::table('shop_offer_price_history')->insert([
            'offer_id' => $offer->id,
            'kind' => 'regular',
            'price_grosze' => $priceGrosze,
            'valid_from' => now()->subDays(10),
            'valid_to' => null,
        ]);

        $offer->forceFill([
            'promo_price_grosze' => $promoPriceGrosze,
            'promo_from' => now()->subHour(),
            'promo_to' => now()->addDays(5),
        ])->save();
    }

    return $offer->refresh();
}

it('manages shipping methods per location, enforces SettingKey limits, and checks owner policy', function () {
    shopSetting(SettingKey::ShopShipping, [
        'max_methods_per_location' => 2,
        'max_fee_grosze' => 3000,
        'max_free_from_grosze' => 50000,
    ]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Wysyłkowy');
    $staff = staffOf($shop, $owner);

    expect(fn () => app(SaveShippingMethod::class)->handle(
        $staff,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 1500, 15000, true, 1),
    ))->toThrow(AuthorizationException::class);

    $kurier = app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 1800, 20000, true, 2),
    );
    $paczkomat = app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Paczkomat', 1200, 10000, true, 1),
    );

    expect($location->activeShippingMethods()->pluck('name')->all())->toBe(['Paczkomat', 'Kurier'])
        ->and($location->minShippingFeeGrosze())->toBe(1200)
        ->and($location->minFreeShippingFromGrosze())->toBe(10000)
        ->and($paczkomat->feeFor(9999))->toBe(1200)
        ->and($paczkomat->feeFor(10000))->toBe(0);

    // Limit metod z SettingKey::ShopShipping
    expect(fn () => app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Orlen Paczka', 1000, null, true, 3),
    ))->toThrow(ValidationException::class);

    // Limit ceny i progu z SettingKey::ShopShipping
    expect(fn () => app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 3500, 10000, true, 1),
        $kurier,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 1500, 60000, true, 1),
        $kurier,
    ))->toThrow(ValidationException::class);

    // Synchronizacja metod przez SaveLocation
    app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: $location->name,
        address: $location->address,
        city: $location->city,
        active: true,
        shippingMethods: [
            new ShippingMethodData('Paczkomat 24/7', 1100, 9000, true, 0, id: $paczkomat->id),
            new ShippingMethodData('Kurier DPD', 1900, 18000, false, 1, id: $kurier->id),
        ],
    ), $location);

    expect($location->activeShippingMethods()->pluck('name')->all())->toBe(['Paczkomat 24/7'])
        ->and($location->shippingMethods()->count())->toBe(2);

    // Pracownik nie może usunąć metody, właściciel może
    expect(fn () => app(DeleteShippingMethod::class)->handle($staff, $kurier))
        ->toThrow(AuthorizationException::class);

    app(DeleteShippingMethod::class)->handle($owner, $kurier);
    expect($location->shippingMethods()->count())->toBe(1);
});

it('sets offer shippable default from catalog area, allows disabling per offer, and forbids fauna shipping', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Fauna, 'FN0001', 'Neon Innesa', 1);
    addShippingCatalogItem($batch, Area::Flora, 'FL0001', 'Anubias', 2);
    addShippingCatalogItem($batch, Area::Equipment, 'SP0001', 'Filtr kubełkowy', 3);
    addShippingCatalogItem($batch, Area::Care, 'CH0001', 'Uzdatniacz wody', 4);
    addShippingCatalogItem($batch, Area::Decorations, 'DK0001', 'Korzeń mangrowca', 5);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Asortyment');

    $faunaOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1200);
    $floraOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Flora, 'FL0001', 2500);
    $equipOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 15000);
    $careOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Care, 'CH0001', 3500);
    $decoOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Decorations, 'DK0001', 4500);

    expect($faunaOffer->shippable)->toBeFalse()
        ->and($floraOffer->shippable)->toBeFalse()
        ->and($equipOffer->shippable)->toBeTrue()
        ->and($careOffer->shippable)->toBeTrue()
        ->and($decoOffer->shippable)->toBeTrue();

    // Sklep wyłącza wysyłkę konkretnej oferty (np. dużego akwarium / ciężkiego sprzętu)
    $updatedEquip = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData(
            locationId: $location->id,
            area: Area::Equipment,
            legacyId: 'SP0001',
            variant: '',
            priceGrosze: 15000,
            validFrom: $equipOffer->valid_from,
            validTo: $equipOffer->valid_to,
            shippable: false,
            updateShippable: true,
        ),
        $equipOffer,
    );
    expect($updatedEquip->shippable)->toBeFalse();

    // Żywe zwierzęta nie mogą mieć włączonej wysyłki
    expect(fn () => app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData(
            locationId: $location->id,
            area: Area::Fauna,
            legacyId: 'FN0001',
            variant: '',
            priceGrosze: 1200,
            validFrom: $faunaOffer->valid_from,
            validTo: $faunaOffer->valid_to,
            shippable: true,
            updateShippable: true,
        ),
        $faunaOffer,
    ))->toThrow(ValidationException::class);
});

it('blocks group shipping when any item is non-shippable and lists blocking items in UI and SubmitCart', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Fauna, 'FN0001', 'Neon Innesa', 1);
    addShippingCatalogItem($batch, Area::Equipment, 'SP0001', 'Filtr zewnętrzny', 2);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Mieszany');
    $kurier = app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier DPD', 1500, 15000, true, 0),
    );

    $fishOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1000);
    $filterOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 8000);

    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $fishOffer->id, 1, add: true);
    app(ChangeCart::class)->handle($customer, $filterOffer->id, 1, add: true);

    $this->actingAs($customer)
        ->get('/koszyk')
        ->assertOk()
        ->assertSee('Pozycje blokujące wysyłkę: Neon Innesa')
        ->assertDontSee('value="shipping:'.$kurier->id.'"', false);

    try {
        app(SubmitCart::class)->handle(
            user: $customer,
            idempotencyKey: (string) Str::uuid(),
            phone: '600100200',
            livingNoticeAccepted: true,
            paymentModesByShop: [$shop->id => PaymentMode::Online->value],
            fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
            shippingMethodIdsByShop: [$shop->id => $kurier->id],
            shippingAddressesByShop: [$shop->id => new ShippingAddressData('Jan Kowalski', 'Polna 5', '60-123', 'Poznań', '600100200')],
        );
        $this->fail('Oczekiwano ValidationException dla pozycji niewysyłalnej.');
    } catch (ValidationException $e) {
        $messages = implode(' ', collect($e->errors())->flatten()->all());
        expect($messages)->toContain('Neon Innesa');
    }
});

it('calculates shipping fee and free shipping threshold per shop group and enforces online payment only', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Equipment, 'SP0001', 'Grzałka 100W', 1);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Sprzętowy');
    $paczkomat = app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Paczkomat', 1299, 10000, true, 0),
    );
    $offer = createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 6000);

    $customer = aquarist();
    $address = new ShippingAddressData('Anna Nowak', 'Kwiatowa 10/3', '60123', 'Poznań', '600200300');

    // 1. Odrzucenie płatności przy odbiorze dla wysyłki
    app(ChangeCart::class)->handle($customer, $offer->id, 1, add: true);
    expect(fn () => app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: (string) Str::uuid(),
        phone: '600200300',
        paymentModesByShop: [$shop->id => PaymentMode::AtPickup->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
        shippingMethodIdsByShop: [$shop->id => $paczkomat->id],
        shippingAddressesByShop: [$shop->id => $address],
    ))->toThrow(ValidationException::class);

    // 2. Odrzucenie wysyłki, gdy płatności online są wyłączone
    config(['payments.driver' => 'disabled']);
    expect(fn () => app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: (string) Str::uuid(),
        phone: '600200300',
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
        shippingMethodIdsByShop: [$shop->id => $paczkomat->id],
        shippingAddressesByShop: [$shop->id => $address],
    ))->toThrow(ValidationException::class);
    config(['payments.driver' => 'fake']);

    // 3. Poniżej progu (60 zł < 100 zł) nalicza koszt wysyłki 12,99 zł
    $ordersBelow = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: (string) Str::uuid(),
        phone: '600200300',
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
        shippingMethodIdsByShop: [$shop->id => $paczkomat->id],
        shippingAddressesByShop: [$shop->id => $address],
    );

    expect($ordersBelow)->toHaveCount(1)
        ->and($ordersBelow[0]->fulfilment_method)->toBe(FulfilmentMethod::Shipping)
        ->and($ordersBelow[0]->payment_mode)->toBe(PaymentMode::Online)
        ->and($ordersBelow[0]->shipping_method_id)->toBe($paczkomat->id)
        ->and($ordersBelow[0]->shipping_method_name)->toBe('Paczkomat')
        ->and($ordersBelow[0]->shipping_fee_grosze)->toBe(1299)
        ->and($ordersBelow[0]->total_grosze)->toBe(7299)
        ->and($ordersBelow[0]->contact?->shipping_postal_code)->toBe('60-123');

    // 4. Powyżej progu (2 × 60 zł = 120 zł >= 100 zł) darmowa wysyłka (0 zł) przez HTTP POST /koszyk/wyslij
    app(ChangeCart::class)->handle($customer, $offer->id, 2, add: true);
    $this->actingAs($customer)
        ->post('/koszyk/wyslij', [
            'key' => (string) Str::uuid(),
            'phone' => '600200300',
            'fulfilment_methods' => [$shop->id => 'shipping:'.$paczkomat->id],
            'payment_modes' => [$shop->id => 'online'],
            'shipping_addresses' => [
                $shop->id => [
                    'recipient_name' => 'Anna Nowak',
                    'street' => 'Kwiatowa 10/3',
                    'postal_code' => '60-123',
                    'city' => 'Poznań',
                    'phone' => '600200300',
                ],
            ],
        ])
        ->assertRedirect(route('orders.index'));

    /** @var Order $freeOrder */
    $freeOrder = Order::latest('id')->firstOrFail();
    expect($freeOrder->fulfilment_method)->toBe(FulfilmentMethod::Shipping)
        ->and($freeOrder->shipping_fee_grosze)->toBe(0)
        ->and($freeOrder->total_grosze)->toBe(12000);
});

it('requires shipping address fields and pseudonymizes shipping address together with order contact', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Care, 'CH0001', 'Pokarm płatkowany', 1);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep RODO');
    $kurier = app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 1500, null, true, 0),
    );
    $offer = createPublishedShippingOffer($owner, $shop, $location, Area::Care, 'CH0001', 3000);

    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 1, add: true);

    // Brak adresu wysyłki daje błąd walidacji
    expect(fn () => app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: (string) Str::uuid(),
        phone: '600300400',
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
        shippingMethodIdsByShop: [$shop->id => $kurier->id],
        shippingAddressesByShop: [$shop->id => new ShippingAddressData('', 'A', 'zly', '', '12')],
    ))->toThrow(ValidationException::class);

    [$order] = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: (string) Str::uuid(),
        phone: '600300400',
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
        shippingMethodIdsByShop: [$shop->id => $kurier->id],
        shippingAddressesByShop: [$shop->id => new ShippingAddressData('Marek Zieliński', 'Leśna 14', '80-222', 'Gdańsk', '501602703')],
    );

    $order->load('contact');
    expect($order->contact)->not->toBeNull()
        ->and($order->contact->shipping_recipient_name)->toBe('Marek Zieliński')
        ->and($order->contact->shipping_street)->toBe('Leśna 14')
        ->and($order->contact->shipping_postal_code)->toBe('80-222')
        ->and($order->contact->shipping_city)->toBe('Gdańsk')
        ->and($order->contact->shipping_phone)->toBe('501602703');

    // Pseudonimizacja usuwa kontakt wraz z adresem dostawy
    $count = app(PseudonymizeOrders::class)->handle($customer->id);
    expect($count)->toBe(1);

    $order->refresh();
    expect($order->contactVisible())->toBeFalse()
        ->and($order->contact()->first())->toBeNull()
        ->and(DB::table('shop_order_contacts')->where('order_id', $order->id)->exists())->toBeFalse();
});

it('shows shipping address in shop panel, records carrier and tracking on Shipped, notifies customer, and shows tracking in order view', function () {
    Notification::fake();

    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Equipment, 'SP0001', 'Lampa LED', 1);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Kurierski');
    $kurier = app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier InPost', 1600, 20000, true, 0),
    );
    $offer = createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 12000);

    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $offer->id, 1, add: true);

    [$order] = app(SubmitCart::class)->handle(
        user: $customer,
        idempotencyKey: (string) Str::uuid(),
        phone: '600500600',
        paymentModesByShop: [$shop->id => PaymentMode::Online->value],
        fulfilmentMethodsByShop: [$shop->id => FulfilmentMethod::Shipping->value],
        shippingMethodIdsByShop: [$shop->id => $kurier->id],
        shippingAddressesByShop: [$shop->id => new ShippingAddressData('Ewa Kaczmarek', 'Słoneczna 8/1', '30-001', 'Kraków', '700800900')],
    );

    app(ApproveOrder::class)->handle($owner, $order);
    app(AdvanceOrder::class)->handle($owner, $order, OrderState::Paid);
    app(AdvanceOrder::class)->handle($owner, $order, OrderState::Preparing);

    // Puste dane przesyłki są odrzucane
    expect(fn () => app(ShipOrder::class)->handle($owner, $order, new ShipOrderData('', '')))
        ->toThrow(ValidationException::class);

    // Oznaczenie jako „Wysłane” z przewoźnikiem i numerem przesyłki
    $shipped = app(ShipOrder::class)->handle($owner, $order, new ShipOrderData('InPost', '620000123456789012345678'));

    expect($shipped->state)->toBe(OrderState::Shipped)
        ->and($shipped->shipping_carrier)->toBe('InPost')
        ->and($shipped->tracking_number)->toBe('620000123456789012345678')
        ->and($shipped->shipped_at)->not->toBeNull()
        ->and(Reservation::where('shop_id', $shop->id)->first()?->state)->toBe('consumed');

    // Klient dostaje powiadomienie z numerem przesyłki i przewoźnikiem
    Notification::assertSentTo($customer, OrderNotice::class, function (OrderNotice $notice) use ($customer): bool {
        if ($notice->kind !== 'shipped') {
            return false;
        }
        $mail = $notice->toMail($customer);
        $body = implode("\n", $mail->introLines);

        return str_contains($body, 'InPost') && str_contains($body, '620000123456789012345678');
    });

    // Klient widzi adres, przewoźnika i numer przesyłki na stronie zamówienia
    $this->actingAs($customer)
        ->get(route('orders.show', $shipped->id))
        ->assertOk()
        ->assertSee('Wysłane')
        ->assertSee('Kurier InPost')
        ->assertSee('Ewa Kaczmarek')
        ->assertSee('Słoneczna 8/1, 30-001 Kraków')
        ->assertSee('InPost')
        ->assertSee('620000123456789012345678');

    // Panel sklepu pokazuje adres dostawy, przewoźnika i numer przesyłki
    inShopPanel($shop, $owner);
    Livewire::test(ViewOrder::class, ['record' => $shipped->getRouteKey()])
        ->assertOk()
        ->assertSee('Ewa Kaczmarek')
        ->assertSee('Słoneczna 8/1, 30-001 Kraków')
        ->assertSee('700800900')
        ->assertSee('InPost')
        ->assertSee('620000123456789012345678');

    // Zamknięcie doręczenia z Shipped -> PickedUp (bez kodu odbioru)
    $delivered = app(AdvanceOrder::class)->handle($owner, $shipped, OrderState::PickedUp);
    expect($delivered->state)->toBe(OrderState::PickedUp)
        ->and($delivered->finished_at)->not->toBeNull();
});

it('displays shipping labels on product page and listings and filters results with wysylka=1', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Fauna, 'FN0001', 'Skalar Alfa', 1);
    addShippingCatalogItem($batch, Area::Equipment, 'SP0001', 'Skalar Filtr', 2);
    addShippingCatalogItem($batch, Area::Equipment, 'SP0002', 'Skalar Akwarium 300L', 3);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Filtry');
    app(SaveShippingMethod::class)->handle(
        $owner,
        $shop,
        $location,
        new ShippingMethodData('Kurier', 1500, 15000, true, 0),
    );

    createPublishedShippingOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 2000, promoPriceGrosze: 1500);
    createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 12000, shippable: true, promoPriceGrosze: 9900);
    createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0002', 50000, shippable: false, promoPriceGrosze: 45000);

    // Strona produktu: wysyłalna oferta z progiem darmowej wysyłki
    $this->get('/katalog/equipment/SP0001')
        ->assertOk()
        ->assertSee('Wysyłka')
        ->assertSee("Darmowa wysyłka od 150,00\u{00A0}zł");

    // Strona produktu: oferta niewysyłalna (fauna i wyłączony sprzęt)
    $this->get('/katalog/fauna/FN0001')
        ->assertOk()
        ->assertSee('Tylko odbiór i dowóz');

    $this->get('/katalog/equipment/SP0002')
        ->assertOk()
        ->assertSee('Tylko odbiór i dowóz');

    // Filtr wysylka=1 w /szukaj
    $this->get('/szukaj?q=Skalar&wysylka=1')
        ->assertOk()
        ->assertSee('Skalar Filtr')
        ->assertDontSee('Skalar Alfa')
        ->assertDontSee('Skalar Akwarium 300L')
        ->assertSee('Filtry (1)')
        ->assertSee('Wysyłka')
        ->assertSee('<meta name="robots" content="noindex,follow">', false);

    // Filtr wysylka=1 w /promocje oraz etykiety
    $this->get('/promocje')
        ->assertOk()
        ->assertSee('Tylko odbiór i dowóz')
        ->assertSee("Darmowa wysyłka od 150,00\u{00A0}zł");

    $this->get('/promocje?wysylka=1')
        ->assertOk()
        ->assertSee('Skalar Filtr')
        ->assertDontSee('Skalar Alfa')
        ->assertDontSee('Skalar Akwarium 300L')
        ->assertSee('Filtry (1)');
});

it('uses lowest free shipping or local delivery threshold with label in cart modal and cart page', function () {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    shopSetting(SettingKey::CartUpsell, [
        'enabled' => true,
        'free_delivery_multiplier' => 1.2,
        'modal_items' => 6,
        'cart_items' => 4,
    ]);

    $batch = createShippingCatalogBatch();
    addShippingCatalogItem($batch, Area::Equipment, 'SP0001', 'Grzałka 50W', 1);
    addShippingCatalogItem($batch, Area::Care, 'CH0001', 'Pokarm 100g', 2);
    addShippingCatalogItem($batch, Area::Fauna, 'FN0001', 'Gupik', 3);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Progi');
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'Rynek 1',
        city: 'Poznań',
        active: true,
        latitude: 52.4064,
        longitude: 16.9252,
        deliveryEnabled: true,
        deliveryRadiusKm: 20,
        deliveryFeeGrosze: 2000,
        deliveryFreeFromGrosze: 20000,
        shippingMethods: [
            new ShippingMethodData('Kurier', 1600, 15000, true, 1),
            new ShippingMethodData('Paczkomat', 1200, 10000, true, 0),
        ],
        postalCode: '61-772',
    ), $location);

    $heaterOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Equipment, 'SP0001', 6000);
    $foodOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Care, 'CH0001', 4200);
    $fishOffer = createPublishedShippingOffer($owner, $shop, $location, Area::Fauna, 'FN0001', 1500);

    $customer = aquarist();

    // Najniższy próg to Paczkomat (100 zł < Kurier 150 zł < dowóz lokalny 200 zł); propozycje tylko wysyłalne w zakresie [1 gr, 48 zł]
    $response = $this->actingAs($customer)
        ->postJson('/koszyk', ['offer_id' => $heaterOffer->id, 'qty' => 1])
        ->assertOk()
        ->assertJsonPath('delivery.offers_delivery', true)
        ->assertJsonPath('delivery.free_from_grosze', 10000)
        ->assertJsonPath('delivery.missing_grosze', 4000)
        ->assertJsonPath('delivery.free_reached', false)
        ->assertJsonPath('delivery.threshold_source', 'shipping')
        ->assertJsonPath('delivery.threshold_label', 'wysyłka: Paczkomat');

    $suggestedIds = collect($response->json('suggestions'))->pluck('offer_id')->all();
    expect($suggestedIds)->toContain($foodOffer->id)
        ->not->toContain($fishOffer->id);

    // Strona /koszyk pokazuje opis progu
    $this->actingAs($customer)
        ->get('/koszyk')
        ->assertOk()
        ->assertSee("Do darmowej dostawy brakuje Ci 40,00\u{00A0}zł (wysyłka: Paczkomat)");

    // Po dodaniu ryby (niewysyłalnej) próg wraca do dowozu lokalnego (200 zł)
    $this->actingAs($customer)
        ->postJson('/koszyk', ['offer_id' => $fishOffer->id, 'qty' => 1])
        ->assertOk()
        ->assertJsonPath('delivery.free_from_grosze', 20000)
        ->assertJsonPath('delivery.missing_grosze', 12500)
        ->assertJsonPath('delivery.threshold_source', 'delivery')
        ->assertJsonPath('delivery.threshold_label', 'dowóz lokalny');
});
