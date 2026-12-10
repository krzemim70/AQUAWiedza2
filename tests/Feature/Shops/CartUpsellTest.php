<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\SuggestCartAdditions;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\SuggestCartAdditionsData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockSource;
use App\Models\User;
use Illuminate\Support\Carbon;

beforeEach(function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
});

function cartUpsellConfigureDelivery(
    User $owner,
    Shop $shop,
    Location $location,
    bool $enabled = true,
    ?int $freeFromGrosze = 10000,
    int $feeGrosze = 1500,
): Location {
    return app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: $location->name,
        address: $location->address,
        city: $location->city,
        phone: $location->phone,
        openingHours: $location->opening_hours,
        active: $location->active,
        latitude: $enabled ? 52.406374 : ($location->latitude ?? 52.406374),
        longitude: $enabled ? 16.925168 : ($location->longitude ?? 16.925168),
        deliveryEnabled: $enabled,
        deliveryRadiusKm: $enabled ? 15 : null,
        deliveryFeeGrosze: $enabled ? $feeGrosze : 0,
        deliveryFreeFromGrosze: $enabled ? $freeFromGrosze : null,
        postalCode: $location->postal_code ?? '61-001',
    ), $location);
}

function cartUpsellOffer(
    User $owner,
    Shop $shop,
    Location $location,
    string $legacyId,
    int $priceGrosze,
    string $variant,
    int $qty = 5,
): Offer {
    $draft = app(SaveOffer::class)->handle($owner, $shop, new OfferData(
        locationId: $location->id,
        area: Area::Fauna,
        legacyId: $legacyId,
        variant: $variant,
        priceGrosze: $priceGrosze,
        validFrom: now()->subHour(),
        validTo: now()->addDays(30),
        freeQty: $qty,
    ));

    return app(PublishOffer::class)->handle($owner, $draft);
}

it('returns JSON payload with missing free delivery amount and filtered suggestions, and keeps redirect without JS', function () {
    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Dowóz');
    $location = cartUpsellConfigureDelivery($owner, $shop, $location, enabled: true, freeFromGrosze: 10000, feeGrosze: 1500);
    $otherLocation = app(SaveLocation::class)->handle($owner, $shop, new LocationData('Druga', 'Polna 2', 'Poznań', latitude: 52.4064, longitude: 16.9252, postalCode: '60-535'));

    [$otherShop, $otherOwner, $otherShopLocation] = openShop('7740001454', 'Inny Sklep');

    // Próg 100,00 zł; dodanie 60,00 zł => brakuje 40,00 zł; mnożnik 1.2 => zakres [1 gr, 4800 gr]
    $main = cartUpsellOffer($owner, $shop, $location, $faunaId, 6000, 'Główna');
    $inRangeMid = cartUpsellOffer($owner, $shop, $location, $faunaId, 2500, 'Średnia');
    $inRangeEdge = cartUpsellOffer($owner, $shop, $location, $faunaId, 4800, 'Graniczna');
    $tooExpensive = cartUpsellOffer($owner, $shop, $location, $faunaId, 4801, 'Za droga');
    $outOfStock = cartUpsellOffer($owner, $shop, $location, $faunaId, 2000, 'Brak stanu', qty: 0);
    $otherLocOffer = cartUpsellOffer($owner, $shop, $otherLocation, $faunaId, 2000, 'Inna placówka');
    $otherShopOffer = cartUpsellOffer($otherOwner, $otherShop, $otherShopLocation, $faunaId, 2000, 'Inny sklep');

    // Bez JS (zwykły POST bez Accept: application/json) -> dotychczasowe przekierowanie
    $noJsUser = aquarist();
    $this->actingAs($noJsUser)
        ->post(route('cart.add'), ['offer_id' => $main->id, 'qty' => 1])
        ->assertRedirect(route('cart.show'))
        ->assertSessionHas('status', 'Dodano do koszyka.');

    // Z JS (fetch JSON) -> pełne dane do okna koszyka
    $jsUser = aquarist();
    $response = $this->actingAs($jsUser)
        ->postJson(route('cart.add'), ['offer_id' => $main->id, 'qty' => 1])
        ->assertOk()
        ->assertJsonPath('cart_count', 1)
        ->assertJsonPath('added.offer_id', $main->id)
        ->assertJsonPath('added.qty_added', 1)
        ->assertJsonPath('added.qty_in_cart', 1)
        ->assertJsonPath('added.price_grosze', 6000)
        ->assertJsonPath('delivery.offers_delivery', true)
        ->assertJsonPath('delivery.free_from_grosze', 10000)
        ->assertJsonPath('delivery.subtotal_grosze', 6000)
        ->assertJsonPath('delivery.missing_grosze', 4000)
        ->assertJsonPath('delivery.free_reached', false)
        ->assertJsonPath('delivery.progress_percent', 60)
        ->assertJsonPath('upsell_enabled', true);

    $suggestedIds = array_column($response->json('suggestions'), 'offer_id');
    expect($suggestedIds)->toBe([$inRangeMid->id, $inRangeEdge->id])
        ->not->toContain($main->id, $tooExpensive->id, $outOfStock->id, $otherLocOffer->id, $otherShopOffer->id);

    // Dodanie kolejnej pozycji (z modala) odświeża próg darmowej dostawy i wyklucza dodaną pozycję z propozycji
    $second = $this->actingAs($jsUser)
        ->postJson(route('cart.add'), ['offer_id' => $inRangeEdge->id, 'qty' => 1])
        ->assertOk()
        ->assertJsonPath('cart_count', 2)
        ->assertJsonPath('delivery.subtotal_grosze', 10800)
        ->assertJsonPath('delivery.missing_grosze', 0)
        ->assertJsonPath('delivery.free_reached', true)
        ->assertJsonPath('delivery.progress_percent', 100);

    $secondSuggestedIds = array_column($second->json('suggestions'), 'offer_id');
    expect($secondSuggestedIds)->not->toContain($main->id, $inRangeEdge->id)
        ->toContain($inRangeMid->id);
});

it('applies free_delivery_multiplier and modal_items from SettingKey CartUpsell', function () {
    shopSetting(SettingKey::CartUpsell, [
        'enabled' => true,
        'free_delivery_multiplier' => 1.5,
        'modal_items' => 2,
        'cart_items' => 4,
    ]);

    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Mnożnik');
    $location = cartUpsellConfigureDelivery($owner, $shop, $location, enabled: true, freeFromGrosze: 10000);

    // Brakuje 4000 gr * 1.5 = 6000 gr
    $main = cartUpsellOffer($owner, $shop, $location, $faunaId, 6000, 'Główna');
    $o1 = cartUpsellOffer($owner, $shop, $location, $faunaId, 2000, 'Poz 1');
    $o2 = cartUpsellOffer($owner, $shop, $location, $faunaId, 5500, 'Poz 2');
    $o3 = cartUpsellOffer($owner, $shop, $location, $faunaId, 6000, 'Poz 3');
    $oTooMuch = cartUpsellOffer($owner, $shop, $location, $faunaId, 6001, 'Poz za droga');

    $customer = aquarist();
    $response = $this->actingAs($customer)
        ->postJson(route('cart.add'), ['offer_id' => $main->id, 'qty' => 1])
        ->assertOk();

    $ids = array_column($response->json('suggestions'), 'offer_id');
    expect($ids)->toHaveCount(2)
        ->toBe([$o1->id, $o2->id])
        ->not->toContain($oTooMuch->id, $o3->id);
});

it('suggests offers without price limit when there is no free delivery threshold, prioritizing in-stock and promotions', function () {
    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Bez Progu');

    MerchantAccount::create([
        'shop_id' => $shop->id,
        'provider' => 'fake',
        'external_merchant_id' => 'fake_merchant_upsell_1',
        'kyc_status' => MerchantAccount::STATUS_VERIFIED,
        'verified_at' => now(),
    ]);

    $main = cartUpsellOffer($owner, $shop, $location, $faunaId, 1500, 'Główna');
    $regularCheap = cartUpsellOffer($owner, $shop, $location, $faunaId, 2000, 'Zwykła tania');
    $promoExpensive = cartUpsellOffer($owner, $shop, $location, $faunaId, 10000, 'Promocyjna');
    $inStockExpensive = cartUpsellOffer($owner, $shop, $location, $faunaId, 15000, 'Na stanie');

    Carbon::setTestNow(now()->addDays(2));

    try {
        app(SetOfferPromotion::class)->handle($owner, $promoExpensive, 8000, now(), now()->addDays(5));
        $inStockExpensive->forceFill([
            'stock_source' => StockSource::Integration,
            'stock_synced_at' => now(),
        ])->save();

        $customer = aquarist();
        $response = $this->actingAs($customer)
            ->postJson(route('cart.add'), ['offer_id' => $main->id, 'qty' => 1])
            ->assertOk()
            ->assertJsonPath('delivery.offers_delivery', false)
            ->assertJsonPath('delivery.free_from_grosze', null)
            ->assertJsonPath('delivery.missing_grosze', null)
            ->assertJsonPath('delivery.free_reached', false);

        $ids = array_column($response->json('suggestions'), 'offer_id');
        expect($ids)->toBe([$inStockExpensive->id, $promoExpensive->id, $regularCheap->id]);
    } finally {
        Carbon::setTestNow();
    }
});

it('excludes own shop offers from SuggestCartAdditions', function () {
    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Własny Sklep');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 2000, 'Wariant A');

    $result = app(SuggestCartAdditions::class)->handle(new SuggestCartAdditionsData(
        user: $owner,
        shopId: $shop->id,
        locationId: $location->id,
        subtotalGrosze: 0,
    ));

    expect($result->suggestions)->toBe([]);
});

it('shows up to 4 suggestions per shop group on /koszyk with the same free delivery threshold', function () {
    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Koszyk');
    $location = cartUpsellConfigureDelivery($owner, $shop, $location, enabled: true, freeFromGrosze: 10000);

    // W koszyku 60,00 zł => brakuje 40,00 zł; max 48,00 zł
    $main = cartUpsellOffer($owner, $shop, $location, $faunaId, 6000, 'W koszyku');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 1100, 'Propozycja W1');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 1200, 'Propozycja W2');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 1300, 'Propozycja W3');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 1400, 'Propozycja W4');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 1500, 'Propozycja W5');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 9000, 'Propozycja Za Droga');

    $customer = aquarist();
    app(ChangeCart::class)->handle($customer, $main->id, 1);

    $this->actingAs($customer)
        ->get(route('cart.show'))
        ->assertOk()
        ->assertSee("Do darmowej dostawy brakuje Ci 40,00\u{00A0}zł")
        ->assertSee('Propozycja W1')
        ->assertSee('Propozycja W2')
        ->assertSee('Propozycja W3')
        ->assertSee('Propozycja W4')
        ->assertDontSee('Propozycja W5')
        ->assertDontSee('Propozycja Za Droga');
});

it('disables suggestions in JSON response and on /koszyk when CartUpsell is disabled', function () {
    shopSetting(SettingKey::CartUpsell, [
        'enabled' => false,
        'free_delivery_multiplier' => 1.2,
        'modal_items' => 6,
        'cart_items' => 4,
    ]);

    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Wyłączony');
    $location = cartUpsellConfigureDelivery($owner, $shop, $location, enabled: true, freeFromGrosze: 10000);

    $main = cartUpsellOffer($owner, $shop, $location, $faunaId, 6000, 'Główna');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 2000, 'Ukryta Propozycja');

    $customer = aquarist();
    $this->actingAs($customer)
        ->postJson(route('cart.add'), ['offer_id' => $main->id, 'qty' => 1])
        ->assertOk()
        ->assertJsonPath('upsell_enabled', false)
        ->assertJsonPath('suggestions', []);

    $this->actingAs($customer)
        ->get(route('cart.show'))
        ->assertOk()
        ->assertDontSee('Ukryta Propozycja')
        ->assertDontSee('data-cart-upsell-shop', false);
});

it('renders global cart modal and marks cart add forms on public pages for authenticated users', function () {
    $faunaId = faunaIds(1)[0];
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Widok');
    cartUpsellOffer($owner, $shop, $location, $faunaId, 2500, 'Wariant Widok');

    $customer = aquarist();
    $this->actingAs($customer)
        ->get(route('catalog.show', ['fauna', $faunaId]))
        ->assertOk()
        ->assertSee('data-cart-modal', false)
        ->assertSee('data-cart-add-form', false)
        ->assertSee('data-cart-nav-link', false)
        ->assertSee('Przejdź do koszyka')
        ->assertSee('Kontynuuj zakupy');
});
