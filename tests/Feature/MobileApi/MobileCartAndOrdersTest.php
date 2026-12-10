<?php

use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Models\DeliveryLocality;
use App\Domain\Shops\Models\FulfilmentMethod;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\ShippingMethod;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function api7CartToken(User $user, string $device = 'Telefon API7 Zakupy'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

it('requires a valid mobile token on all cart and order endpoints', function (): void {
    $this->getJson('/api/v1/cart')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/cart/items', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->patchJson('/api/v1/cart/items/1', ['qty' => 2])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson('/api/v1/cart/items/1')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/cart/accept-prices')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/cart/submit', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/orders')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/orders/1')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/orders/1/close')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/orders/1/reorder')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/orders/1/review', ['rating' => 5])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

it('manages cart items, shows delivery thresholds, requires accepting price changes and submits atomically with idempotency key', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Mobilny');
    $location->update([
        'delivery_enabled' => true,
        'delivery_radius_km' => 15,
        'delivery_fee_grosze' => 1900,
        'delivery_free_from_grosze' => 10000,
    ]);

    $faunaId = faunaIds(1)[0];
    $careEntry = app(Catalog::class)->snapshot(Area::Care)[0];

    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 10);
    app(PublishOffer::class)->handle(
        $owner,
        app(SaveOffer::class)->handle(
            $owner,
            $shop,
            new OfferData($location->id, Area::Care, $careEntry->id, '250 ml', 2500, now()->subHour(), now()->addDays(30), 5),
        ),
    );

    $customer = aquarist();
    $token = api7CartToken($customer);

    // Dodanie do koszyka: widoczny próg darmowego dowozu (2 * 1500 = 3000 gr, brakuje 7000 gr).
    $added = $this->withToken($token)
        ->postJson('/api/v1/cart/items', ['offer_id' => $offer->id, 'qty' => 2])
        ->assertCreated()
        ->assertJsonPath('data.items_count', 2)
        ->assertJsonPath('data.total_grosze', 3000)
        ->assertJsonPath('data.price_changed', false)
        ->assertJsonPath('data.needs_living_notice', true)
        ->assertJsonPath('data.groups.0.delivery.offers_delivery', true)
        ->assertJsonPath('data.groups.0.delivery.free_from_grosze', 10000)
        ->assertJsonPath('data.groups.0.free_delivery_threshold.free_from_grosze', 10000)
        ->assertJsonPath('data.groups.0.free_delivery_threshold.missing_grosze', 7000)
        ->assertJsonPath('data.groups.0.free_delivery_threshold.free_reached', false);

    expect($added->json('data.groups.0.items.0.offer_id'))->toBe($offer->id);

    // Zmiana ilości przez PATCH.
    $this->withToken($token)
        ->patchJson("/api/v1/cart/items/{$offer->id}", ['qty' => 3])
        ->assertOk()
        ->assertJsonPath('data.items_count', 3)
        ->assertJsonPath('data.total_grosze', 4500)
        ->assertJsonPath('data.groups.0.free_delivery_threshold.missing_grosze', 5500);

    // Sklep zmienia cenę oferty z 1500 gr na 2100 gr -> koszyk oznacza zmianę ceny i blokuje wysyłkę.
    app(SaveOffer::class)->handle(
        $owner,
        $shop,
        offerData($location, $faunaId, price: 2100, qty: 10),
        $offer,
    );

    $changedCart = $this->withToken($token)
        ->getJson('/api/v1/cart')
        ->assertOk()
        ->assertJsonPath('data.price_changed', true)
        ->assertJsonPath('data.groups.0.items.0.price_grosze', 2100)
        ->assertJsonPath('data.groups.0.items.0.price_seen_grosze', 1500)
        ->assertJsonPath('data.groups.0.items.0.price_changed', true);

    expect($changedCart->json('data.price_change_message'))->not->toBeNull()
        ->and($changedCart->json('data.groups.0.items.0.issue'))->toContain('Zaakceptuj nową cenę');

    $idempotencyKey = 'mob-cart-submit-0001';

    // Próba wysyłki bez akceptacji nowej ceny kończy się 422.
    $this->withToken($token)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 700',
            'living_notice' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    expect(Order::count())->toBe(0);

    // Akceptacja nowej ceny odblokowuje wysyłkę.
    $this->withToken($token)
        ->postJson('/api/v1/cart/accept-prices')
        ->assertOk()
        ->assertJsonPath('data.price_changed', false)
        ->assertJsonPath('data.price_change_message', null)
        ->assertJsonPath('data.groups.0.items.0.price_seen_grosze', 2100)
        ->assertJsonPath('data.groups.0.items.0.issue', null);

    // Atomowa wysyłka z nagłówkiem Idempotency-Key tworzy dokładnie jedno zamówienie.
    $firstSubmit = $this->withToken($token)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 700',
            'living_notice' => true,
        ])
        ->assertCreated()
        ->assertJsonPath('data.idempotent_replay', false)
        ->assertJsonCount(1, 'data.orders')
        ->assertJsonPath('data.orders.0.state', OrderState::New->value)
        ->assertJsonPath('data.orders.0.total_grosze', 6300);

    $orderId = (int) $firstSubmit->json('data.orders.0.id');
    expect(Order::count())->toBe(1);

    // Powtórka z tym samym Idempotency-Key zwraca 200 i to samo zamówienie bez duplikatu.
    $this->withToken($token)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 700',
            'living_notice' => true,
        ])
        ->assertOk()
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonCount(1, 'data.orders')
        ->assertJsonPath('data.orders.0.id', $orderId);

    expect(Order::count())->toBe(1);

    // Powtórka tego samego klucza ze zmienionym telefonem jest odrzucana (422).
    $this->withToken($token)
        ->withHeader('Idempotency-Key', $idempotencyKey)
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 999',
            'living_notice' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    // Dodanie i usunięcie pozycji z koszyka przez DELETE.
    $this->withToken($token)
        ->postJson('/api/v1/cart/items', ['offer_id' => $offer->id, 'qty' => 1])
        ->assertCreated()
        ->assertJsonPath('data.items_count', 1);

    $this->withToken($token)
        ->deleteJson("/api/v1/cart/items/{$offer->id}")
        ->assertOk()
        ->assertJsonPath('data.items_count', 0)
        ->assertJsonCount(0, 'data.groups');
});

it('shows customer orders with ean13 and pickup code, enforces cancel and post-pickup review rules and hides foreign orders', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Zamówienia');
    $faunaId = faunaIds(1)[0];
    $offer = publishedOffer($owner, $shop, $location, $faunaId, qty: 10);

    $customer = aquarist();
    $otherCustomer = aquarist();
    $customerToken = api7CartToken($customer);
    $otherToken = api7CartToken($otherCustomer);
    $ownerToken = api7CartToken($owner);

    // 1. Zamówienie do anulowania przez klienta w stanie New.
    $this->withToken($customerToken)
        ->postJson('/api/v1/cart/items', ['offer_id' => $offer->id, 'qty' => 1])
        ->assertCreated();

    $cancelableOrderId = (int) $this->withToken($customerToken)
        ->withHeader('Idempotency-Key', 'mob-order-cancel-001')
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 100 200',
            'living_notice' => true,
        ])
        ->assertCreated()
        ->json('data.orders.0.id');

    $this->withToken($customerToken)
        ->postJson("/api/v1/orders/{$cancelableOrderId}/close", ['reason' => 'Zmiana planów'])
        ->assertOk()
        ->assertJsonPath('data.state', OrderState::Closed->value)
        ->assertJsonPath('data.can_close', false);

    // 2. Zamówienie realizowane: zatwierdzenie (EAN-13), gotowe do odbioru (kod odbioru), odbiór i opinia.
    $this->withToken($customerToken)
        ->postJson('/api/v1/cart/items', ['offer_id' => $offer->id, 'qty' => 2])
        ->assertCreated();

    $orderId = (int) $this->withToken($customerToken)
        ->withHeader('Idempotency-Key', 'mob-order-pickup-002')
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 100 200',
            'living_notice' => true,
        ])
        ->assertCreated()
        ->json('data.orders.0.id');

    $order = Order::findOrFail($orderId);

    // Opinia przed odbiorem jest zabroniona (403).
    $this->withToken($customerToken)
        ->postJson("/api/v1/orders/{$orderId}/review", ['rating' => 5, 'comment' => 'Za wcześnie'])
        ->assertForbidden();

    // Sklep zatwierdza zamówienie (nadaje EAN-13) i oznacza gotowość do odbioru.
    app(ApproveOrder::class)->handle($owner, $order);
    app(AdvanceOrder::class)->handle($owner, $order->refresh(), OrderState::Ready);

    // Po zatwierdzeniu klient nie może już zamknąć zamówienia (403).
    $this->withToken($customerToken)
        ->postJson("/api/v1/orders/{$orderId}/close")
        ->assertForbidden();

    // Symulacja zamówienia opłaconego online z 6-cyfrowym kodem odbioru w stanie Ready.
    $order->refresh()->forceFill([
        'payment_mode' => PaymentMode::Online,
        'pickup_code_encrypted' => '482913',
    ])->save();

    $readyDetail = $this->withToken($customerToken)
        ->getJson("/api/v1/orders/{$orderId}")
        ->assertOk()
        ->assertJsonPath('data.state', OrderState::Ready->value)
        ->assertJsonPath('data.ean13', $order->ean13)
        ->assertJsonPath('data.pickup_code', '482913')
        ->assertJsonPath('data.pickup.ean13', $order->ean13)
        ->assertJsonPath('data.pickup.pickup_code', '482913')
        ->assertJsonPath('data.can_review', false)
        ->assertJsonPath('data.can_close', false);

    expect($readyDetail->json('data.ean13'))->toMatch('/^[0-9]{13}$/')
        ->and($readyDetail->json('data.events.0'))->not->toHaveKey('actor_id');

    // Cudze zamówienie zwraca 404 na wszystkich endpointach (zarówno dla innego klienta, jak i właściciela sklepu na trasie klienta).
    foreach ([$otherToken, $ownerToken] as $foreignToken) {
        $this->withToken($foreignToken)
            ->getJson("/api/v1/orders/{$orderId}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($foreignToken)
            ->postJson("/api/v1/orders/{$orderId}/close")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($foreignToken)
            ->postJson("/api/v1/orders/{$orderId}/review", ['rating' => 5])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($foreignToken)
            ->postJson("/api/v1/orders/{$orderId}/reorder")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');
    }

    // Lista zamówień innego klienta jest pusta (brak wycieku zamówień i danych osobowych).
    $this->withToken($otherToken)
        ->getJson('/api/v1/orders')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    // Po odbiorze (z podaniem kodu odbioru) kod odbioru znika, a klient może ocenić sklep i ponowić zamówienie.
    app(AdvanceOrder::class)->handle($owner, $order->refresh(), OrderState::PickedUp, pickupCode: '482913');

    $this->withToken($customerToken)
        ->getJson("/api/v1/orders/{$orderId}")
        ->assertOk()
        ->assertJsonPath('data.state', OrderState::PickedUp->value)
        ->assertJsonPath('data.pickup_code', null)
        ->assertJsonPath('data.can_review', true)
        ->assertJsonPath('data.can_reorder', true);

    $this->withToken($customerToken)
        ->postJson("/api/v1/orders/{$orderId}/review", [
            'rating' => 5,
            'comment' => 'Szybki odbiór i zdrowa obsada.',
        ])
        ->assertCreated()
        ->assertJsonPath('data.order_id', $orderId)
        ->assertJsonPath('data.rating', 5)
        ->assertJsonPath('data.comment', 'Szybki odbiór i zdrowa obsada.');

    expect(Review::where('order_id', $orderId)->count())->toBe(1);

    // Druga opinia do tego samego zamówienia jest zablokowana (403).
    $this->withToken($customerToken)
        ->postJson("/api/v1/orders/{$orderId}/review", ['rating' => 4])
        ->assertForbidden();

    // Ponowne dodanie do koszyka po odbiorze.
    $this->withToken($customerToken)
        ->postJson("/api/v1/orders/{$orderId}/reorder")
        ->assertOk()
        ->assertJsonPath('data.added_count', 1);
});

it('returns delivery localities within radius and supports submitting cart with local delivery or courier shipping', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Dostawy');
    $location->update([
        'delivery_enabled' => true,
        'delivery_radius_km' => 15,
        'delivery_fee_grosze' => 1900,
        'delivery_free_from_grosze' => 10000,
    ]);

    $nearLocality = DeliveryLocality::create([
        'name' => 'Testowo Bliskie',
        'commune' => 'Testowo Bliskie',
        'voivodeship' => 'wielkopolskie',
        'latitude' => 52.4064,
        'longitude' => 16.9252,
    ]);
    $farLocality = DeliveryLocality::create([
        'name' => 'Testowo Dalekie',
        'commune' => 'Testowo Dalekie',
        'voivodeship' => 'pomorskie',
        'latitude' => 54.3520,
        'longitude' => 18.6466,
    ]);

    $shippingMethod = ShippingMethod::forceCreate([
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'name' => 'Kurier DPD',
        'fee_grosze' => 1500,
        'free_from_grosze' => 12000,
        'active' => true,
        'sort_order' => 1,
    ]);

    $careEntry = app(Catalog::class)->snapshot(Area::Care)[0];
    $careOffer = app(PublishOffer::class)->handle(
        $owner,
        app(SaveOffer::class)->handle(
            $owner,
            $shop,
            new OfferData($location->id, Area::Care, $careEntry->id, '250 ml', 2500, now()->subHour(), now()->addDays(30), 10),
        ),
    );

    $customer = aquarist();
    $token = api7CartToken($customer);

    // Koszyk zwraca miejscowości w zasięgu dowozu (bez miejscowości poza promieniem 15 km) oraz aktywną wysyłkę kurierską.
    $cartResponse = $this->withToken($token)
        ->postJson('/api/v1/cart/items', ['offer_id' => $careOffer->id, 'qty' => 2])
        ->assertCreated()
        ->assertJsonPath('data.groups.0.delivery.offers_delivery', true)
        ->assertJsonPath('data.groups.0.shipping.offers_shipping', true)
        ->assertJsonPath('data.groups.0.shipping.options.0.id', $shippingMethod->id)
        ->assertJsonPath('data.groups.0.shipping.options.0.fee_grosze', 1500)
        ->assertJsonPath('data.groups.0.shipping.options.0.free_from_grosze', 12000);

    $localities = (array) $cartResponse->json('data.groups.0.delivery.localities');
    $localityIds = array_column($localities, 'id');
    expect($localityIds)->toContain($nearLocality->id)
        ->and($localityIds)->not->toContain($farLocality->id);

    // Błędny adres dowozu zwraca 422 z błędami przypisanymi do pól.
    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'mob-delivery-err-001')
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 700',
            'payment_modes' => [(string) $shop->id => PaymentMode::Online->value],
            'fulfilment_methods' => [(string) $shop->id => FulfilmentMethod::Delivery->value],
            'delivery_addresses' => [
                (string) $shop->id => [
                    'locality_id' => $nearLocality->id,
                    'street' => 'A',
                    'postal_code' => 'zly',
                ],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure([
            'error' => [
                'details' => [
                    "delivery_addresses.{$shop->id}.street",
                    "delivery_addresses.{$shop->id}.postal_code",
                ],
            ],
        ]);

    // Poprawna wysyłka z dowozem lokalnym dolicza opłatę za dowóz z API.
    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'mob-delivery-ok-0001')
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 700',
            'payment_modes' => [(string) $shop->id => PaymentMode::Online->value],
            'fulfilment_methods' => [(string) $shop->id => FulfilmentMethod::Delivery->value],
            'delivery_addresses' => [
                (string) $shop->id => [
                    'locality_id' => $nearLocality->id,
                    'street' => 'ul. Wodna 12',
                    'postal_code' => '61-772',
                ],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.orders.0.fulfilment_method', FulfilmentMethod::Delivery->value)
        ->assertJsonPath('data.orders.0.delivery_fee_grosze', 1900)
        ->assertJsonPath('data.orders.0.total_grosze', 6900);

    // Ponowne dodanie do koszyka i zamówienie z wysyłką kurierską.
    $this->withToken($token)
        ->postJson('/api/v1/cart/items', ['offer_id' => $careOffer->id, 'qty' => 1])
        ->assertCreated();

    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'mob-shipping-ok-0001')
        ->postJson('/api/v1/cart/submit', [
            'phone' => '+48 500 600 700',
            'payment_modes' => [(string) $shop->id => PaymentMode::Online->value],
            'fulfilment_methods' => [(string) $shop->id => FulfilmentMethod::Shipping->value],
            'shipping_method_ids' => [(string) $shop->id => $shippingMethod->id],
            'shipping_addresses' => [
                (string) $shop->id => [
                    'recipient_name' => 'Jan Kowalski',
                    'street' => 'ul. Morska 5',
                    'postal_code' => '80-001',
                    'city' => 'Gdańsk',
                    'phone' => '+48 500 600 700',
                ],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.orders.0.fulfilment_method', FulfilmentMethod::Shipping->value)
        ->assertJsonPath('data.orders.0.shipping_fee_grosze', 1500)
        ->assertJsonPath('data.orders.0.total_grosze', 4000);
});
