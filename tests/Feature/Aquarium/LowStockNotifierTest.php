<?php

use App\Domain\Aquarium\Actions\ArchiveSupply;
use App\Domain\Aquarium\Actions\RecordSupplyEvent;
use App\Domain\Aquarium\Actions\SaveSupply;
use App\Domain\Aquarium\Actions\SendDueReminders;
use App\Domain\Aquarium\Contracts\LowStockNotifier;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Data\SupplyEventData;
use App\Domain\Aquarium\Models\SupplyEventKind;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Actions\SavePushSubscription;
use App\Domain\Notifications\Contracts\PushTransport;
use App\Domain\Notifications\Data\PushDeliveryResult;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\Data\PushSubscriptionData;
use App\Domain\Notifications\Models\PushSubscription;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Data\OfferData;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-01 07:00:00', 'Europe/Warsaw')->utc());
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::PushNotifications, ['enabled' => true, 'reminder_hour' => 8, 'low_stock_default' => false]);
    shopSetting(SettingKey::Supplies, ['tank' => 5, 'fishroom' => 50, 'low_stock_lead_days' => 14]);
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 20]);
});

afterEach(fn () => Carbon::setTestNow());

function bindLowStockPushTransport(): object
{
    $transport = new class implements PushTransport
    {
        /** @var list<array{endpoint: string, payload: PushPayload}> */
        public array $sent = [];

        public function send(PushSubscription $subscription, PushPayload $payload): PushDeliveryResult
        {
            $this->sent[] = ['endpoint' => $subscription->endpoint, 'payload' => $payload];

            return new PushDeliveryResult(true, false, 201, 'Created');
        }
    };

    app()->instance(PushTransport::class, $transport);

    return $transport;
}

it('sends a low-stock push notification once per episode and notifies again after opening a new package', function () {
    $transport = bindLowStockPushTransport();
    Carbon::setTestNow(Carbon::parse('2026-06-01 08:00:00', 'Europe/Warsaw')->utc());

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Zapasów');
    app(PublishOffer::class)->handle($owner, app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($location->id, Area::Care, 'CH0021', '100 g', 1900, now()->subHour(), now()->addDays(60), 5),
    ));

    $user = aquarist();
    $tank = tankFor($user, 'Salon 120');
    app(SavePushSubscription::class)->handle($user, new PushSubscriptionData(
        endpoint: 'https://push.example.test/sub/low-stock',
        p256dh: 'p256dh-val',
        authToken: 'auth-val',
    ));
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, push: true);

    // 40 g, 2 g co 1 dzień = 20 dni (powyżej progu 14 dni).
    $supply = app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH0021',
        unit: 'g',
        packageAmount: '40',
        doseAmount: '2',
        remainingAmount: '40',
        intervalDays: 1,
    ));

    // Zapas wystarczający: nic nie wychodzi.
    Carbon::setTestNow(Carbon::parse('2026-06-01 08:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(0);
    $this->assertDatabaseCount('tank_supply_low_stock_notices', 0);

    // Po 6 dniach zostało 28 g = 14 dni (w progu 14 dni): wychodzi jedno powiadomienie z linkiem do zakładki Zapasy i ofert.
    Carbon::setTestNow(Carbon::parse('2026-06-07 08:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(1)
        ->and($transport->sent)->toHaveCount(1);

    $payload = $transport->sent[0]['payload'];
    expect($payload->title)->toBe('Kończy się zapas: Salon 120')
        ->and($payload->body)->toContain('Szacujemy, że TetraMin Flakes skończy się za około 14 dni.')
        ->and($payload->body)->toContain(route('catalog.show', ['care', 'CH0021'], false))
        ->and($payload->url)->toBe(route('aquarium.tank', ['tank' => $tank->id, 'karta' => 'zapasy'], false))
        ->and($supply->fresh()->low_stock_notified_at)->not->toBeNull();
    $this->assertDatabaseCount('tank_supply_low_stock_notices', 1);

    // Drugie uruchomienie tego samego dnia i kolejnego dnia nie dubluje powiadomienia.
    Carbon::setTestNow(Carbon::parse('2026-06-07 09:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(1);

    Carbon::setTestNow(Carbon::parse('2026-06-08 08:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(1);

    // Otwarcie nowego opakowania (+40 g -> 66 g = 33 dni) zaczyna nowy epizod.
    Carbon::setTestNow(Carbon::parse('2026-06-08 10:00:00', 'Europe/Warsaw')->utc());
    app(RecordSupplyEvent::class)->handle($user, $supply->id, new SupplyEventData(SupplyEventKind::Restock, 'restock-episode-2'));
    expect($supply->fresh()->low_stock_notified_at)->toBeNull();

    // Po uzupełnieniu zapas jest wystarczający: brak wysyłki.
    Carbon::setTestNow(Carbon::parse('2026-06-09 08:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(1);

    // Po 19 dniach od uzupełnienia zostało 28 g = 14 dni: przychodzi kolejne powiadomienie dla nowego epizodu.
    Carbon::setTestNow(Carbon::parse('2026-06-28 08:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(1)
        ->and($transport->sent)->toHaveCount(2);
    $this->assertDatabaseCount('tank_supply_low_stock_notices', 2);

    // Kolejne uruchomienie w drugim epizodzie nie dubluje wiadomości.
    Carbon::setTestNow(Carbon::parse('2026-06-29 08:30:00', 'Europe/Warsaw')->utc());
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(2);
});

it('does not notify for supplies without a schedule, missing tank volume or archived supplies', function () {
    $transport = bindLowStockPushTransport();
    Carbon::setTestNow(Carbon::parse('2026-06-05 09:00:00', 'Europe/Warsaw')->utc());

    $user = aquarist();
    $tank = tankFor($user);
    expect($tank->volume_liters)->toBeNull();

    app(SavePushSubscription::class)->handle($user, new PushSubscriptionData('https://push.example.test/sub/missing', 'k1', 'a1'));
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, push: true);

    // Bez harmonogramu (interval_days = null).
    app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH0021',
        unit: 'g',
        packageAmount: '100',
        doseAmount: '2',
        remainingAmount: '2',
    ));

    // Dawka na litry przy braku litrażu zbiornika (brak danych).
    app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH0089',
        unit: 'ml',
        packageAmount: '250',
        doseAmount: '5',
        remainingAmount: '5',
        dosePerLiters: '100',
        intervalDays: 1,
    ));

    // Zapas z harmonogramem i niskim stanem, ale zarchiwizowany.
    $archived = app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH0021',
        unit: 'g',
        packageAmount: '100',
        doseAmount: '2',
        remainingAmount: '4',
        intervalDays: 1,
    ));
    app(ArchiveSupply::class)->handle($user, $archived->id);

    expect(app(LowStockNotifier::class)->handle(Carbon::now('Europe/Warsaw')))->toBe(0)
        ->and($transport->sent)->toHaveCount(0);
    $this->assertDatabaseCount('tank_supply_low_stock_notices', 0);
});

it('does not notify when low-stock preference is off, subscription is missing, global push is off or account is suspended', function () {
    $transport = bindLowStockPushTransport();
    Carbon::setTestNow(Carbon::parse('2026-06-05 09:00:00', 'Europe/Warsaw')->utc());

    $userWithSub = aquarist();
    $tankA = tankFor($userWithSub, 'Zbiornik A');
    app(SavePushSubscription::class)->handle($userWithSub, new PushSubscriptionData('https://push.example.test/sub/pref-off', 'k1', 'a1'));
    app(SaveSupply::class)->handle($userWithSub, $tankA->id, new SupplyData(
        catalogId: 'CH0021',
        unit: 'g',
        packageAmount: '100',
        doseAmount: '2',
        remainingAmount: '10',
        intervalDays: 1,
    ));

    $userWithoutSub = aquarist();
    $tankB = tankFor($userWithoutSub, 'Zbiornik B');
    app(SaveNotificationPreference::class)->handle($userWithoutSub, Topic::LowStock, push: true);
    app(SaveSupply::class)->handle($userWithoutSub, $tankB->id, new SupplyData(
        catalogId: 'CH0021',
        unit: 'g',
        packageAmount: '100',
        doseAmount: '2',
        remainingAmount: '10',
        intervalDays: 1,
    ));

    // Domyślnie preferencja LowStock jest wyłączona, a drugi użytkownik nie ma subskrypcji.
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(0);
    $this->assertDatabaseCount('tank_supply_low_stock_notices', 0);

    // Włączenie preferencji, ale globalny przełącznik push jest wyłączony.
    app(SaveNotificationPreference::class)->handle($userWithSub, Topic::LowStock, push: true);
    Carbon::setTestNow(now()->addMinute());
    shopSetting(SettingKey::PushNotifications, ['enabled' => false, 'reminder_hour' => 8, 'low_stock_default' => false]);
    expect(app(LowStockNotifier::class)->handle(Carbon::now('Europe/Warsaw')))->toBe(0)
        ->and($transport->sent)->toHaveCount(0);

    // Zawieszone konto nie dostaje powiadomień nawet przy włączonym push i preferencji.
    Carbon::setTestNow(now()->addMinute());
    shopSetting(SettingKey::PushNotifications, ['enabled' => true, 'reminder_hour' => 8, 'low_stock_default' => false]);
    $userWithSub->forceFill(['suspended_at' => now()])->save();
    expect(app(SendDueReminders::class)->handle())->toBe(0)
        ->and($transport->sent)->toHaveCount(0);
    $this->assertDatabaseCount('tank_supply_low_stock_notices', 0);

    // Po zdjęciu zawieszenia powiadomienie wychodzi tylko dla użytkownika z subskrypcją i preferencją.
    $userWithSub->forceFill(['suspended_at' => null])->save();
    expect(app(SendDueReminders::class)->handle())->toBe(1)
        ->and($transport->sent)->toHaveCount(1);
});

it('uses the configured low_stock_lead_days threshold and does not duplicate after manual usage in the same episode', function () {
    $transport = bindLowStockPushTransport();
    Carbon::setTestNow(Carbon::parse('2026-06-05 09:00:00', 'Europe/Warsaw')->utc());
    shopSetting(SettingKey::Supplies, ['tank' => 5, 'fishroom' => 50, 'low_stock_lead_days' => 5]);

    $user = aquarist();
    $tank = tankFor($user, 'Nano');
    app(SavePushSubscription::class)->handle($user, new PushSubscriptionData('https://push.example.test/sub/threshold', 'k1', 'a1'));
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, push: true);

    // 14 g, 2 g co 1 dzień = 7 dni (powyżej progu 5 dni).
    $supply = app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH0021',
        unit: 'g',
        packageAmount: '100',
        doseAmount: '2',
        remainingAmount: '14',
        intervalDays: 1,
    ));

    expect(app(LowStockNotifier::class)->handle(Carbon::now('Europe/Warsaw')))->toBe(0)
        ->and($transport->sent)->toHaveCount(0);

    // Podniesienie progu w ustawieniach do 7 dni uruchamia powiadomienie (bez linku do ofert, bo brak ofert).
    Carbon::setTestNow(now()->addMinute());
    shopSetting(SettingKey::Supplies, ['tank' => 5, 'fishroom' => 50, 'low_stock_lead_days' => 7]);

    expect(app(LowStockNotifier::class)->handle(Carbon::now('Europe/Warsaw')))->toBe(1)
        ->and($transport->sent)->toHaveCount(1)
        ->and($transport->sent[0]['payload']->body)->toBe('Szacujemy, że TetraMin Flakes skończy się za około 7 dni.');

    // Ręczne kliknięcie „Zastosowałem” w tym samym epizodzie nie wysyła duplikatu.
    app(RecordSupplyEvent::class)->handle($user, $supply->id, new SupplyEventData(SupplyEventKind::Use, 'manual-use-1'));
    Carbon::setTestNow(now()->addDay());

    expect(app(LowStockNotifier::class)->handle(Carbon::now('Europe/Warsaw')))->toBe(0)
        ->and($transport->sent)->toHaveCount(1);
});
