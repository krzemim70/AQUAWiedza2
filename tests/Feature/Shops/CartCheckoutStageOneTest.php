<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\ProposeOrderAdjustment;
use App\Domain\Shops\Actions\PseudonymizeOrders;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\RejectOrder;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderInvoice;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 20]);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Sklep z pełnymi danymi rejestrowymi Omnibus i jedną placówką odbioru.
 *
 * @return array{0: Shop, 1: User, 2: Location}
 */
function stageOneShop(
    string $nip,
    string $name,
    string $address = 'ul. Wodna 10, 60-001 Poznań',
    string $phone = '+48 61 123 45 67',
    string $email = 'kontakt@sklep.test',
): array {
    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle(
        $owner,
        $name,
        $nip,
        address: $address,
        contactPhone: $phone,
        contactEmail: $email,
    );
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'Rynek 1',
        city: 'Poznań',
        openingHours: 'Pn-Pt 10:00-18:00',
        latitude: 52.4064,
        longitude: 16.9252,
        postalCode: '61-001',
    ));

    return [$shop, $owner, $location];
}

function stageOneOffer(User $owner, Shop $shop, Location $location, Area $area, string $legacyId, int $price = 1500, int $qty = 5): Offer
{
    $draft = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, $area, $legacyId, '', $price, now()->subHour(), now()->addDays(30), $qty),
    );

    return app(PublishOffer::class)->handle($owner, $draft);
}

it('requires the versioned living animals notice only when the cart contains covered areas', function () {
    Notification::fake();
    [$shop, $owner, $location] = stageOneShop('5260250274', 'Akwarystyka Warta');
    $faunaId = faunaIds(1)[0];
    $equipmentId = app(Catalog::class)->snapshot(Area::Equipment)[0]->id;

    $faunaOffer = stageOneOffer($owner, $shop, $location, Area::Fauna, $faunaId);
    $equipmentOffer = stageOneOffer($owner, $shop, $location, Area::Equipment, $equipmentId);
    $customer = aquarist();

    // Koszyk z fauną pokazuje aktualną treść z ustawień i blokuje wysyłkę bez potwierdzenia.
    $this->actingAs($customer)->post(route('cart.add'), ['offer_id' => $faunaOffer->id, 'qty' => 1])->assertRedirect(route('cart.show'));
    $defaultNotice = SettingKey::ShopWithdrawalNotice->default()['text'];
    $this->get(route('cart.show'))->assertOk()->assertSee($defaultNotice)->assertSee('name="living_notice"', false);

    $updatedText = 'Zaktualizowane pouczenie o braku prawa odstąpienia dla żywych zwierząt (art. 38 pkt 4 UPK).';
    shopSetting(SettingKey::ShopWithdrawalNotice, [
        'areas' => ['fauna'],
        'version' => '2',
        'text' => $updatedText,
    ]);
    $this->get(route('cart.show'))->assertOk()->assertSee($updatedText);

    $this->post(route('cart.submit'), ['key' => 'klucz-fauna-01', 'phone' => '600 100 200'])
        ->assertSessionHasErrors('living_notice');
    expect(Order::count())->toBe(0)->and(DB::table('shop_cart_items')->count())->toBe(1);

    $this->post(route('cart.submit'), ['key' => 'klucz-fauna-01', 'phone' => '600 100 200', 'living_notice' => '1'])
        ->assertRedirect(route('orders.index'));
    expect(Order::sole()->withdrawal_notice_version)->toBe('2');

    // Koszyk wyłącznie ze sprzętem nie wyświetla checkboxa i wysyła się bez living_notice.
    $this->post(route('cart.add'), ['offer_id' => $equipmentOffer->id, 'qty' => 1])->assertRedirect(route('cart.show'));
    $this->get(route('cart.show'))->assertOk()->assertDontSee('name="living_notice"', false)->assertDontSee($updatedText);
    $this->post(route('cart.submit'), ['key' => 'klucz-sprzet-01', 'phone' => '600 100 200'])
        ->assertRedirect(route('orders.index'));

    $equipmentOrder = Order::latest('id')->firstOrFail();
    expect($equipmentOrder->withdrawal_notice_version)->toBeNull();
});

it('displays full Omnibus seller details in the cart and persists immutable snapshots on orders', function () {
    Notification::fake();
    ShopTermsVersion::create([
        'version' => '2026.2',
        'title' => 'Regulamin dla Sklepów',
        'summary' => 'Zasady etapu I',
        'body' => 'Treść regulaminu dla sklepów.',
        'effective_from' => now()->subDay(),
    ]);
    shopSetting(SettingKey::ConsentVersion, '3');

    [$shop, $owner, $location] = stageOneShop(
        '5260250274',
        'Sklep Omnibus',
        'ul. Koralowa 7, 61-001 Poznań',
        '+48 61 987 65 43',
        'biuro@omnibus.test',
    );
    $offer = stageOneOffer($owner, $shop, $location, Area::Fauna, faunaIds(1)[0]);
    $customer = aquarist();

    $this->actingAs($customer)->post(route('cart.add'), ['offer_id' => $offer->id, 'qty' => 2])->assertRedirect(route('cart.show'));
    $this->get(route('cart.show'))->assertOk()
        ->assertSee('Sklep Omnibus')
        ->assertSee('5260250274')
        ->assertSee('ul. Koralowa 7, 61-001 Poznań')
        ->assertSee('+48 61 987 65 43')
        ->assertSee('biuro@omnibus.test')
        ->assertSee('Sprzedawca jest przedsiębiorcą.')
        ->assertSee('Stroną umowy sprzedaży jest wybrany sklep')
        ->assertSee('Rezerwacja online z odbiorem osobistym')
        ->assertDontSee('dane do przelewu');

    $this->post(route('cart.submit'), ['key' => 'klucz-omnibus-01', 'phone' => '600 200 300', 'living_notice' => '1'])
        ->assertRedirect(route('orders.index'));

    $order = Order::sole();
    expect($order->payment_mode)->toBe(PaymentMode::AtPickup)
        ->and($order->commission_bps)->toBe(0)
        ->and($order->commission_grosze)->toBe(0)
        ->and($order->customer_terms_version)->toBe('3')
        ->and($order->shop_terms_version)->toBe('2026.2')
        ->and($order->seller_snapshot)->toBe([
            'name' => 'Sklep Omnibus',
            'nip' => '5260250274',
            'address' => 'ul. Koralowa 7, 61-001 Poznań',
            'email' => 'biuro@omnibus.test',
            'phone' => '+48 61 987 65 43',
        ]);

    // Późniejsza zmiana danych sklepu nie zmienia migawki wyświetlanej w zamówieniu.
    $shop->update(['name' => 'Nowa Nazwa Sklepu', 'address' => 'ul. Inna 99']);
    $this->get(route('orders.show', $order->id))->assertOk()
        ->assertSee('Sklep Omnibus')
        ->assertSee('ul. Koralowa 7, 61-001 Poznań')
        ->assertSee('5260250274')
        ->assertDontSee('ul. Inna 99');
});

it('validates invoice NIP, stores invoices across multi-shop orders, exports them and removes them on pseudonymization and account deletion', function () {
    Notification::fake();
    [$shopA, $ownerA, $locA] = stageOneShop('5260250274', 'Sklep Alfa');
    [$shopB, $ownerB, $locB] = stageOneShop('7740001454', 'Sklep Beta');
    [$faunaA, $faunaB] = faunaIds(2);
    $offerA = stageOneOffer($ownerA, $shopA, $locA, Area::Fauna, $faunaA);
    $offerB = stageOneOffer($ownerB, $shopB, $locB, Area::Fauna, $faunaB);
    $customer = aquarist();

    $this->actingAs($customer)->post(route('cart.add'), ['offer_id' => $offerA->id, 'qty' => 1])->assertRedirect(route('cart.show'));
    $this->post(route('cart.add'), ['offer_id' => $offerB->id, 'qty' => 1])->assertRedirect(route('cart.show'));

    // Błędny NIP blokuje wysyłkę i zostawia koszyk otwarty.
    $this->post(route('cart.submit'), [
        'key' => 'klucz-faktura-01',
        'phone' => '600 100 200',
        'invoice_requested' => '1',
        'buyer_nip' => '1234567890',
        'company_name' => 'Koral Sp. z o.o.',
        'company_address' => 'ul. Morska 5, 80-001 Gdańsk',
        'living_notice' => '1',
    ])->assertSessionHasErrors('buyer_nip');
    expect(Order::count())->toBe(0)
        ->and(OrderInvoice::count())->toBe(0)
        ->and(DB::table('shop_cart_items')->count())->toBe(2);

    // Poprawny NIP zapisuje fakturę dla każdego zamówienia z koszyka wielosklepowego.
    $this->post(route('cart.submit'), [
        'key' => 'klucz-faktura-02',
        'phone' => '600 100 200',
        'invoice_requested' => '1',
        'buyer_nip' => '525-224-84-81',
        'company_name' => 'Koral Sp. z o.o.',
        'company_address' => 'ul. Morska 5, 80-001 Gdańsk',
        'living_notice' => '1',
    ])->assertRedirect(route('orders.index'));

    $orders = Order::orderBy('id')->get();
    expect($orders)->toHaveCount(2)->and(OrderInvoice::count())->toBe(2);
    foreach ($orders as $order) {
        $this->assertDatabaseHas('shop_order_invoices', [
            'order_id' => $order->id,
            'buyer_nip' => '5252248481',
            'company_name' => 'Koral Sp. z o.o.',
            'address' => 'ul. Morska 5, 80-001 Gdańsk',
        ]);
    }

    $orderA = $orders[0];
    // Widoczne w szczegółach zamówienia klienta.
    $this->get(route('orders.show', $orderA->id))->assertOk()
        ->assertSee('Dane do faktury')
        ->assertSee('5252248481')
        ->assertSee('Koral Sp. z o.o.')
        ->assertSee('ul. Morska 5, 80-001 Gdańsk');

    // Widoczne w eksporcie RODO.
    $export = $this->post(route('account.privacy.export'))->assertOk()
        ->assertJsonPath('orders.0.payment_mode', 'at_pickup')
        ->assertJsonPath('orders.0.seller_snapshot.nip', '5260250274')
        ->assertJsonPath('orders.0.invoice', [
            'buyer_nip' => '5252248481',
            'company_name' => 'Koral Sp. z o.o.',
            'address' => 'ul. Morska 5, 80-001 Gdańsk',
        ]);
    expect($export->json('orders.0.items.0'))->toHaveKey('qty_confirmed', null);

    // Widoczne w panelu sklepu przed fiskalizacją.
    inShopPanel($shopA, $ownerA);
    $this->get("/panel-sklepu/{$shopA->id}/zamowienia/{$orderA->id}")->assertOk()
        ->assertSee('Faktura na firmę (nabij NIP na paragonie)')
        ->assertSee('5252248481')
        ->assertSee('Koral Sp. z o.o.')
        ->assertSee('ul. Morska 5, 80-001 Gdańsk');

    // Po minięciu pseudonymize_at znika z widoków i eksportu, zanim jeszcze ruszy zadanie pseudonimizacji.
    app(RejectOrder::class)->handle($ownerA, $orderA, 'brak_aktualnej_oferty');
    Carbon::setTestNow(now()->addDays(91));

    expect($orderA->refresh()->contactVisible())->toBeFalse();
    $this->actingAs($customer)->get(route('orders.show', $orderA->id))->assertOk()
        ->assertDontSee('5252248481')
        ->assertDontSee('Koral Sp. z o.o.');

    Cache::forget('account-export:'.$customer->id);
    $this->post(route('account.privacy.export'))->assertOk()
        ->assertJsonPath('orders.0.invoice', null);

    inShopPanel($shopA, $ownerA);
    $this->get("/panel-sklepu/{$shopA->id}/zamowienia/{$orderA->id}")->assertOk()
        ->assertDontSee('Faktura na firmę (nabij NIP na paragonie)')
        ->assertDontSee('5252248481');

    // Po PseudonymizeOrders wiersz faktury zostaje trwale usunięty z bazy.
    expect(app(PseudonymizeOrders::class)->handle())->toBe(1);
    $this->assertDatabaseMissing('shop_order_invoices', ['order_id' => $orderA->id]);

    // Usunięcie konta usuwa wiersz faktury dla pozostałych zamówień użytkownika.
    $orderB = $orders[1];
    $this->assertDatabaseHas('shop_order_invoices', ['order_id' => $orderB->id]);
    $this->actingAs($customer)->delete(route('account.privacy.delete'), [
        'current_password' => 'password',
        'confirmation' => 'USUŃ',
    ])->assertRedirect(route('login'));
    $this->assertDatabaseMissing('shop_order_invoices', ['order_id' => $orderB->id]);
});

it('replays identical checkouts by cart_hash and rejects reusing an idempotency key for a different cart', function () {
    Notification::fake();
    [$shop, $owner, $location] = stageOneShop('5260250274', 'Sklep Hash');
    [$id1, $id2] = faunaIds(2);
    $offer1 = stageOneOffer($owner, $shop, $location, Area::Fauna, $id1);
    $offer2 = stageOneOffer($owner, $shop, $location, Area::Fauna, $id2);
    $customer = aquarist();

    app(ChangeCart::class)->handle($customer, $offer1->id, 1);
    $first = app(SubmitCart::class)->handle($customer, 'klucz-hash-01', '600 100 200', livingNoticeAccepted: true);

    $checkout = Checkout::sole();
    expect($checkout->cart_hash)->toMatch('/^[a-f0-9]{64}$/');

    // Powtórzenie tego samego żądania przy pustym już koszyku zwraca pierwsze zamówienie.
    $replay = app(SubmitCart::class)->handle($customer, 'klucz-hash-01', '600 100 200');
    expect($replay)->toHaveCount(1)->and($replay[0]->id)->toBe($first[0]->id)->and(Order::count())->toBe(1);

    // Nowy koszyk pod użytym wcześniej kluczem rzuca ValidationException i nie tworzy zamówienia.
    app(ChangeCart::class)->handle($customer, $offer2->id, 2);
    expect(fn () => app(SubmitCart::class)->handle($customer, 'klucz-hash-01', '600 100 200', livingNoticeAccepted: true))
        ->toThrow(ValidationException::class);
    expect(Order::count())->toBe(1)->and(DB::table('shop_cart_items')->count())->toBe(1);
});

it('handles the full HTTP quantity adjustment flow for both customer acceptance and cancellation', function () {
    Notification::fake();
    [$shop, $owner, $location] = stageOneShop('5260250274', 'Sklep Korekta');
    [$id1, $id2] = faunaIds(2);
    $offer1 = stageOneOffer($owner, $shop, $location, Area::Fauna, $id1, price: 2000, qty: 5);
    $offer2 = stageOneOffer($owner, $shop, $location, Area::Fauna, $id2, price: 1000, qty: 5);
    $customer = aquarist();
    $other = aquarist();

    // Scenariusz 1: akceptacja korekty przez HTTP.
    app(ChangeCart::class)->handle($customer, $offer1->id, 3);
    app(ChangeCart::class)->handle($customer, $offer2->id, 2);
    [$order] = app(SubmitCart::class)->handle($customer, 'klucz-korekta-01', '600 100 200', livingNoticeAccepted: true);

    $items = $order->items()->orderBy('id')->get();
    app(ProposeOrderAdjustment::class)->handle(
        $owner,
        $order,
        [$items[0]->id => 2, $items[1]->id => 1],
        'Zostały tylko 2 sztuki pierwszej pozycji i 1 drugiej.',
    );

    $this->actingAs($customer)->get(route('orders.show', $order->id))->assertOk()
        ->assertSee('Propozycja korekty ilości')
        ->assertSee('Zostały tylko 2 sztuki pierwszej pozycji i 1 drugiej.')
        ->assertSee('Zamówiono')
        ->assertSee('Dostępne')
        ->assertSee("50,00\u{00A0}zł")
        ->assertSee('Akceptuję zmienioną ilość i kwotę')
        ->assertSee('Rezygnuję z zamówienia');

    // Obcy użytkownik dostaje 404 na akceptację korekty.
    $this->actingAs($other)->post(route('orders.accept-adjustment', $order->id))->assertNotFound();

    // Klient akceptuje korektę.
    $this->actingAs($customer)->post(route('orders.accept-adjustment', $order->id))
        ->assertRedirect(route('orders.show', $order->id));

    $order->refresh();
    expect($order->state)->toBe(OrderState::Confirmed)
        ->and($order->total_grosze)->toBe(5000)
        ->and($order->ean13)->toMatch('/^2\d{12}$/');

    $this->get(route('orders.show', $order->id))->assertOk()
        ->assertSee($order->ean13)
        ->assertSee('Kopiuj numer zamówienia')
        ->assertSee('Płatność w sklepie przy odbiorze osobistym')
        ->assertDontSee('Kopiuj tytuł przelewu');

    // Scenariusz 2: rezygnacja klienta z korekty przez HTTP zwalnia rezerwację.
    app(ChangeCart::class)->handle($customer, $offer1->id, 2);
    [$second] = app(SubmitCart::class)->handle($customer, 'klucz-korekta-02', '600 100 200', livingNoticeAccepted: true);
    $secondItem = $second->items()->sole();
    app(ProposeOrderAdjustment::class)->handle($owner, $second, [$secondItem->id => 1], 'Brak 1 sztuki na stanie.');

    expect($offer1->refresh()->free_qty)->toBe(2)->and($offer1->reserved_qty)->toBe(3);

    $this->actingAs($customer)->post(route('orders.close', $second->id))
        ->assertRedirect(route('orders.show', $second->id));

    expect($second->refresh()->state)->toBe(OrderState::Closed)
        ->and($offer1->refresh()->free_qty)->toBe(3)
        ->and($offer1->reserved_qty)->toBe(2);
});
