<?php

use App\Domain\Aquarium\Actions\SaveSupply;
use App\Domain\Aquarium\Actions\SendLowStockNotices;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Models\RestockProposalStatus;
use App\Domain\Aquarium\Models\SupplyEventSource;
use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\IdentityAccess\MobileTokenPolicy;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Contracts\PushTransport;
use App\Domain\Notifications\Data\PushDeliveryResult;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Notifications\Models\MobilePushPlatform;
use App\Domain\Notifications\Models\PushSubscription;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SetAvailableQuantity;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\PickedUpOrderItem;
use App\Domain\Shops\Events\OrderPickedUp;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

afterEach(function (): void {
    Carbon::setTestNow();
});

/** @return array{0: Batch, 1: Record} */
function seedCareCatalogProduct(string $legacyId = 'CH0089', string $name = 'Seachem Acid Buffer'): array
{
    $batch = Batch::query()->active()->first();
    if ($batch === null) {
        $batch = Batch::create([
            'state' => Batch::ACTIVE,
            'active_slot' => 1,
            'checksum' => hash('sha256', 'rebuy-care-batch'),
            'files' => [],
            'counts' => ['care' => 1],
            'errors' => [],
            'activated_at' => now(),
        ]);
    }

    $record = catalogRecord(Area::Care, $legacyId);
    Entry::firstOrCreate(
        ['batch_id' => $batch->id, 'record_id' => $record->id],
        [
            'position' => 1,
            'product_name' => $name,
            'fields' => ['produkt' => $name, 'producent' => 'Seachem'],
            'tokens' => ['produkt' => [$name], 'producent' => ['Seachem']],
            'search_text' => strtolower($legacyId.' '.$name),
        ],
    );

    return [$batch, $record];
}

function createPublishedCareOffer(
    User $owner,
    Shop $shop,
    Location $location,
    string $legacyId,
    string $variant = '250 ml',
    int $priceGrosze = 2500,
    int $qty = 10,
    ?string $ean = null,
): Offer {
    $activation = (array) app(Settings::class)->get(SettingKey::ShopActivation);
    if (($activation['threshold'] ?? null) !== 1) {
        shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    }

    $offer = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData(
            locationId: $location->id,
            area: Area::Care,
            legacyId: $legacyId,
            variant: $variant,
            priceGrosze: $priceGrosze,
            validFrom: now()->subHour(),
            validTo: now()->addDays(30),
            freeQty: $qty,
            ean: $ean,
        ),
    );

    return app(PublishOffer::class)->handle($owner, $offer);
}

function placeAndPickUpOrder(User $customer, User $shopOwner, Offer $offer, int $qty = 1): Order
{
    app(ChangeCart::class)->handle($customer, $offer->id, $qty);
    $orders = app(SubmitCart::class)->handle(
        $customer,
        'chk-'.Str::lower(Str::random(16)),
        '500600700',
    );
    $order = $orders[0];
    $order = app(ApproveOrder::class)->handle($shopOwner, $order);
    $order = app(AdvanceOrder::class)->handle($shopOwner, $order, OrderState::Ready);

    return app(AdvanceOrder::class)->handle($shopOwner, $order, OrderState::PickedUp);
}

test('odebrane zamówienie ze znanymi danymi z oferty automatycznie zwiększa istniejący zapas i zapisuje zdarzenie idempotentnie', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw')->utc());
    seedCareCatalogProduct('CH0089', 'Seachem Prime');
    [$shop, $owner, $location] = openShop('5260250274', 'AquaSklep');
    $offer = createPublishedCareOffer($owner, $shop, $location, 'CH0089', variant: '250 ml', priceGrosze: 3500, qty: 10);

    $customer = aquarist();
    $tank = tankFor($customer, 'Główny');
    $supply = app(SaveSupply::class)->handle($customer, $tank->id, new SupplyData(
        catalogId: 'CH0089',
        unit: 'ml',
        packageAmount: '250',
        doseAmount: '5',
        remainingAmount: '30',
        intervalDays: 7,
    ));

    $order = placeAndPickUpOrder($customer, $owner, $offer, qty: 2);
    $orderItem = $order->items()->firstOrFail();

    $supply->refresh();
    expect((float) $supply->remaining_amount)->toBe(530.0);

    $events = TankSupplyEvent::where('supply_id', $supply->id)->get();
    expect($events)->toHaveCount(1);
    expect((float) $events[0]->delta_amount)->toBe(500.0);
    expect($events[0]->source)->toBe(SupplyEventSource::Order);
    expect($events[0]->idempotency_key)->toBe('order-item:'.$orderItem->id);

    $proposal = TankSupplyRestockProposal::where('order_item_id', $orderItem->id)->first();
    expect($proposal)->not->toBeNull();
    expect($proposal->status)->toBe(RestockProposalStatus::Applied);

    // Powtórzone zdarzenie odbioru nie dubluje zapasu ani zdarzenia w historii.
    OrderPickedUp::dispatch(
        orderId: $order->id,
        userId: $customer->id,
        shopId: $shop->id,
        shopName: $shop->name,
        pickedUpAt: CarbonImmutable::now('UTC'),
        items: [
            new PickedUpOrderItem(
                orderItemId: $orderItem->id,
                offerId: $offer->id,
                area: Area::Care,
                legacyId: 'CH0089',
                name: 'Seachem Prime',
                variant: '250 ml',
                ean: null,
                qty: 2,
                priceGrosze: 3500,
            ),
        ],
    );

    $supply->refresh();
    expect((float) $supply->remaining_amount)->toBe(530.0);
    expect(TankSupplyEvent::where('supply_id', $supply->id)->count())->toBe(1);
});

test('odebrane zamówienie dla użytkownika z jednym zbiornikiem tworzy nowy zapas na podstawie zweryfikowanej specyfikacji po EAN', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw')->utc());
    [, $record] = seedCareCatalogProduct('CH0090', 'Easy-Life ProFito');
    $admin = User::factory()->admin()->create();
    RecordSpec::create([
        'record_id' => $record->id,
        'status' => RecordSpecStatus::Verified,
        'source_kind' => SpecSourceKind::ManufacturerLabel,
        'source_ref' => 'Etykieta producenta',
        'evidence_quote' => '10 ml na 100 l raz w tygodniu.',
        'ean' => '8715837000100',
        'attributes' => [
            'dose_amount' => 10,
            'dose_per_liters' => 100,
            'unit' => 'ml',
            'interval_days' => 7,
            'packages' => [
                ['ean' => '8715837000100', 'package_amount' => 500, 'unit' => 'ml', 'label' => 'Butelka 500'],
            ],
        ],
        'verified_by' => $admin->id,
        'verified_at' => now(),
    ]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Roślinny');
    // Wariant oferty nie zawiera jednostki, ale EAN oferty wskazuje wariant w zweryfikowanej bazie wiedzy.
    $offer = createPublishedCareOffer($owner, $shop, $location, 'CH0090', variant: 'Duża butelka', priceGrosze: 4900, qty: 5, ean: '8715837000100');

    $customer = aquarist();
    $tank = tankFor($customer, 'Roślinne');

    placeAndPickUpOrder($customer, $owner, $offer, qty: 1);

    $supply = TankSupply::where('tank_id', $tank->id)->where('catalog_id', 'CH0090')->first();
    expect($supply)->not->toBeNull();
    expect($supply->unit)->toBe(SupplyUnit::Ml);
    expect((float) $supply->package_amount)->toBe(500.0);
    expect((float) $supply->remaining_amount)->toBe(500.0);
    expect((float) $supply->dose_amount)->toBe(10.0);
    expect($supply->interval_days)->toBe(7);
    expect(TankSupplyEvent::where('supply_id', $supply->id)->count())->toBe(1);
});

test('brak jednostki lub wielkości opakowania nie zgaduje danych i tworzy propozycję do potwierdzenia na stronie i w API v1', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw')->utc());
    seedCareCatalogProduct('CH0091', 'Pokarm Premium');
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Pokarm');
    // Wariant "250" nie ma jawnej jednostki - system nie zgaduje jednostki.
    $offer = createPublishedCareOffer($owner, $shop, $location, 'CH0091', variant: '250', priceGrosze: 1990, qty: 10);

    $customer = aquarist();
    $tank = tankFor($customer, 'Krewetkarium');

    placeAndPickUpOrder($customer, $owner, $offer, qty: 2);

    expect(TankSupply::where('tank_id', $tank->id)->count())->toBe(0);

    $proposal = TankSupplyRestockProposal::ownedBy($customer)->pending()->first();
    expect($proposal)->not->toBeNull();
    expect($proposal->unit)->toBeNull();
    expect($proposal->package_amount)->toBeNull();
    expect($proposal->missing_fields)->toContain('unit', 'package_amount');

    // Strona „Zapasy” pokazuje propozycję z „brak danych”.
    $this->actingAs($customer)
        ->get(route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'zapasy']))
        ->assertOk()
        ->assertSee('Propozycje uzupełnienia z odebranych zamówień')
        ->assertSee('Pokarm Premium')
        ->assertSee('brak danych');

    // API v1 zwraca propozycję w /api/v1/supplies i pozwala ją potwierdzić.
    $token = $customer->createToken('test-app', [MobileTokenPolicy::ABILITY])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/supplies')
        ->assertOk()
        ->assertJsonPath('restock_proposals.0.id', $proposal->id)
        ->assertJsonPath('restock_proposals.0.unit', null)
        ->assertJsonPath('restock_proposals.0.unit_label', 'brak danych')
        ->assertJsonPath('restock_proposals.0.package_amount', null)
        ->assertJsonPath('restock_proposals.0.package_amount_label', 'brak danych')
        ->assertJsonPath('meta.pending_proposals_count', 1);

    $this->withToken($token)
        ->postJson("/api/v1/supplies/proposals/{$proposal->id}/confirm", [
            'tank_id' => $tank->id,
            'unit' => 'g',
            'package_amount' => 100,
        ])
        ->assertCreated()
        ->assertJsonPath('data.proposal.status', 'confirmed')
        ->assertJsonPath('data.supply.unit', 'g')
        ->assertJsonPath('data.supply.remaining_amount', 200)
        ->assertJsonPath('data.supply.last_purchased.offer_id', $offer->id)
        ->assertJsonPath('data.supply.last_purchased.shop_name', 'Sklep Pokarm');

    expect(TankSupplyRestockProposal::ownedBy($customer)->pending()->count())->toBe(0);
    expect(TankSupplyEvent::where('source', SupplyEventSource::Order->value)->count())->toBe(1);
});

test('przy kilku zbiornikach powstaje propozycja z brakiem zbiornika oraz można ją odrzucić przez API v1', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw')->utc());
    seedCareCatalogProduct('CH0092', 'Uzdatniacz Wody');
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Akwarystyczny');
    $offer = createPublishedCareOffer($owner, $shop, $location, 'CH0092', variant: '250 ml', priceGrosze: 2200, qty: 10);

    $customer = aquarist(fishroom: true);
    tankFor($customer, 'Zbiornik A');
    tankFor($customer, 'Zbiornik B');

    placeAndPickUpOrder($customer, $owner, $offer, qty: 1);

    expect(TankSupply::count())->toBe(0);
    $proposal = TankSupplyRestockProposal::ownedBy($customer)->pending()->first();
    expect($proposal)->not->toBeNull();
    expect($proposal->tank_id)->toBeNull();
    expect($proposal->unit)->toBe(SupplyUnit::Ml);
    expect((float) $proposal->package_amount)->toBe(250.0);
    expect($proposal->missing_fields)->toContain('tank');

    $token = $customer->createToken('test-app', [MobileTokenPolicy::ABILITY])->plainTextToken;
    $this->withToken($token)
        ->postJson("/api/v1/supplies/proposals/{$proposal->id}/dismiss")
        ->assertOk()
        ->assertJsonPath('data.proposal.status', 'dismissed');

    expect(TankSupplyRestockProposal::ownedBy($customer)->pending()->count())->toBe(0);
});

test('alert kończy się zapas działa raz na epizod według progu z ustawień, nie powstaje bez harmonogramu i pokazuje zmianę ceny oraz niedostępność oferty', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw')->utc());
    seedCareCatalogProduct('CH0089', 'Seachem Acid Buffer');
    [$shop1, $owner1, $location1] = openShop('5260250274', 'Sklep Ulubiony');
    [$shop2, $owner2, $location2] = openShop('5250007738', 'Sklep Drugi');

    $offer1 = createPublishedCareOffer($owner1, $shop1, $location1, 'CH0089', variant: '250 g', priceGrosze: 2500, qty: 10);
    createPublishedCareOffer($owner2, $shop2, $location2, 'CH0089', variant: '250 g', priceGrosze: 3200, qty: 5);

    $customer = aquarist(fishroom: true);
    $tank = tankFor($customer, 'Tanganika');

    // Klient kupuje i odbiera ofertę za 25,00 zł (automatycznie tworzy zapas 250 g).
    placeAndPickUpOrder($customer, $owner1, $offer1, qty: 1);

    $supply = TankSupply::where('tank_id', $tank->id)->where('catalog_id', 'CH0089')->firstOrFail();

    // Bez harmonogramu (interval_days = null) alert NIE powstaje nawet przy niskim stanie.
    $supply->forceFill(['remaining_amount' => '10.00', 'dose_amount' => '10.00', 'interval_days' => null])->save();
    app(SaveNotificationPreference::class)->handle($customer, Topic::LowStock, email: true, push: true);

    $sentEmails = [];
    Event::listen(MessageSent::class, static function (MessageSent $event) use (&$sentEmails): void {
        $sentEmails[] = $event->message;
    });

    // Zapas bez harmonogramu -> 0 alertów.
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(0);
    expect($sentEmails)->toHaveCount(0);

    // Zapas z harmonogramem na 10 dni przy domyślnym progu 7 dni -> nadal 0 alertów.
    $supply->forceFill(['remaining_amount' => '20.00', 'dose_amount' => '10.00', 'interval_days' => 5])->save();
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(0);
    expect($sentEmails)->toHaveCount(0);

    // Sklep podnosi cenę ostatnio kupionej oferty z 25,00 zł na 29,90 zł.
    app(SaveOffer::class)->handle(
        $owner1,
        $shop1,
        new OfferData(
            locationId: $location1->id,
            area: Area::Care,
            legacyId: 'CH0089',
            variant: '250 g',
            priceGrosze: 2990,
            validFrom: $offer1->valid_from,
            validTo: $offer1->valid_to,
            freeQty: $offer1->free_qty,
        ),
        $offer1,
    );

    // Rejestrujemy Web Push i Mobile Push (Expo) dla sprawdzenia wszystkich kanałów.
    $pushTransport = new class implements PushTransport
    {
        /** @var list<PushPayload> */
        public array $captured = [];

        public function send(PushSubscription $subscription, PushPayload $payload): PushDeliveryResult
        {
            $this->captured[] = $payload;

            return new PushDeliveryResult(true, false, 201);
        }
    };
    app()->instance(PushTransport::class, $pushTransport);
    PushSubscription::create([
        'user_id' => $customer->id,
        'endpoint' => 'https://push.example.test/sub-1',
        'endpoint_hash' => PushSubscription::hashEndpoint('https://push.example.test/sub-1'),
        'p256dh' => 'test-key',
        'auth_token' => 'test-auth',
        'content_encoding' => 'aes128gcm',
    ]);
    shopSetting(SettingKey::MobilePush, [
        'enabled' => true,
        'expo_api_url' => 'https://exp.host/--/api/v2/push/send',
        'timeout_seconds' => 5,
    ]);
    Http::fake(['https://exp.host/*' => Http::response(['data' => ['status' => 'ok']], 200)]);
    MobilePushDevice::create([
        'user_id' => $customer->id,
        'expo_token' => 'ExponentPushToken[test-device-1]',
        'token_hash' => MobilePushDevice::hashToken('ExponentPushToken[test-device-1]'),
        'platform' => MobilePushPlatform::Android,
        'device_name' => 'Pixel',
    ]);

    // Prognoza spada do 5 dni (poniżej domyślnego progu 7 dni).
    $supply->forceFill(['remaining_amount' => '10.00', 'dose_amount' => '10.00', 'interval_days' => 5])->save();

    // 1. uruchomienie -> alert wysłany (e-mail, web push, mobile push).
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(1);
    expect($sentEmails)->toHaveCount(1);
    expect($pushTransport->captured)->toHaveCount(1);
    Http::assertSentCount(1);

    $body = (string) ($sentEmails[0]->getHtmlBody() ?: $sentEmails[0]->getTextBody());
    expect($body)
        ->toContain('Seachem Acid Buffer')
        ->toContain('szacunek')
        ->toContain('5 dni')
        ->toContain('Sklep Ulubiony')
        ->toContain('29,90 zł')
        ->toContain('zmiana ceny')
        ->toContain('25,00 zł')
        ->toContain('/katalog/care/CH0089');

    // Push zawiera szacunek i link do ofert, ale bez ujawniania historii zakupów i nazwy sklepu.
    expect($pushTransport->captured[0]->body)
        ->toContain('Szacujemy')
        ->toContain('Seachem Acid Buffer')
        ->toContain('/katalog/care/CH0089')
        ->not->toContain('Sklep Ulubiony');

    // API v1 pokazuje last_purchased z informacją o zmianie ceny, a karta produktu wyróżnia ofertę.
    $token = $customer->createToken('test-app', [MobileTokenPolicy::ABILITY])->plainTextToken;
    $this->withToken($token)
        ->getJson('/api/v1/supplies')
        ->assertOk()
        ->assertJsonPath('data.0.last_purchased.offer_id', $offer1->id)
        ->assertJsonPath('data.0.last_purchased.shop_name', 'Sklep Ulubiony')
        ->assertJsonPath('data.0.last_purchased.available', true)
        ->assertJsonPath('data.0.last_purchased.price_grosze', 2500)
        ->assertJsonPath('data.0.last_purchased.current_price_grosze', 2990)
        ->assertJsonPath('data.0.last_purchased.price_changed', true);

    $this->actingAs($customer)
        ->get(route('catalog.show', ['care', 'CH0089']))
        ->assertOk()
        ->assertSee('Ostatnio kupione')
        ->assertSee('zmiana ceny');

    // 2. uruchomienie w tym samym epizodzie -> 0 (raz na epizod!).
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(0);
    expect($sentEmails)->toHaveCount(1);

    // Uzupełnienie zapasu otwiera nowy epizod, a poprzednia oferta staje się niedostępna (stan 0).
    TankSupplyEvent::create([
        'supply_id' => $supply->id,
        'occurred_at' => now()->addMinute(),
        'delta_amount' => '250.00',
        'source' => SupplyEventSource::Manual,
        'idempotency_key' => 'manual-restock-ep2',
    ]);
    $supply->forceFill([
        'remaining_amount' => '10.00',
        'balance_at' => now()->addMinutes(2),
        'low_stock_notified_at' => null,
    ])->save();

    $offer1->refresh();
    app(SetAvailableQuantity::class)->handle($owner1, $offer1, $offer1->version, 0, true, 'Brak na stanie');

    Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'Europe/Warsaw')->utc());
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(1);
    expect($sentEmails)->toHaveCount(2);

    $bodyUnavailable = (string) ($sentEmails[1]->getHtmlBody() ?: $sentEmails[1]->getTextBody());
    expect($bodyUnavailable)
        ->toContain('nie jest obecnie dostępna')
        ->toContain('/katalog/care/CH0089');

    $this->withToken($token)
        ->getJson('/api/v1/supplies')
        ->assertOk()
        ->assertJsonPath('data.0.last_purchased.available', false)
        ->assertJsonPath('data.0.last_purchased.current_price_grosze', null);
});

test('alert niskiego zapasu respektuje brak zgody, ciszę nocną oraz dzienny limit bez trwałego blokowania epizodu', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw')->utc());
    seedCareCatalogProduct('CH0089', 'Seachem Prime');

    $customer = aquarist();
    $tank = tankFor($customer, 'Salon');
    $supply = app(SaveSupply::class)->handle($customer, $tank->id, new SupplyData(
        catalogId: 'CH0089',
        unit: 'ml',
        packageAmount: '250',
        doseAmount: '10',
        remainingAmount: '10',
        intervalDays: 5,
    ));

    $sentCount = 0;
    Event::listen(MessageSent::class, static function () use (&$sentCount): void {
        $sentCount++;
    });

    // 1. Brak zgody (LowStock domyślnie wyłączony) -> 0 wysłanych, brak wpisu w epizodach.
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(0);
    expect($sentCount)->toBe(0);
    expect(DB::table('tank_supply_low_stock_notices')->where('supply_id', $supply->id)->exists())->toBeFalse();

    // 2. Włączamy preferencję, ale dzienny limit jest już wyczerpany -> pominięty, bez trwałego oznaczenia epizodu.
    app(SaveNotificationPreference::class)->handle($customer, Topic::LowStock, email: true);
    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 1,
        'unsubscribe_link_days' => 60,
    ]);
    DB::table('notification_daily_counts')->insert([
        'user_id' => $customer->id,
        'local_date' => '2026-12-10',
        'sent_count' => 1,
        'skipped_count' => 0,
        'updated_at' => now(),
    ]);

    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(0);
    expect($sentCount)->toBe(0);
    expect(DB::table('tank_supply_low_stock_notices')->where('supply_id', $supply->id)->exists())->toBeFalse();

    // 3. O 23:00 (cisza nocna) limit jest na kolejny dzień (2026-12-11, gdzie jest wolny slot) -> kolejkowane z opóźnieniem do 08:00.
    Carbon::setTestNow(Carbon::parse('2026-12-10 23:00:00', 'Europe/Warsaw')->utc());
    expect(app(SendLowStockNotices::class)->handle(now('Europe/Warsaw')))->toBe(1);
    expect(DB::table('notification_dispatches')
        ->where('user_id', $customer->id)
        ->where('topic', Topic::LowStock->value)
        ->whereNotNull('scheduled_for')
        ->exists())->toBeTrue();
    expect(DB::table('notification_daily_counts')
        ->where('user_id', $customer->id)
        ->where('local_date', '2026-12-11')
        ->value('sent_count'))->toBe(1);
});
