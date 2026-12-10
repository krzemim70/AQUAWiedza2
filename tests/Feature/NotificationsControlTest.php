<?php

use App\Domain\Aquarium\Actions\CreateReminder;
use App\Domain\Aquarium\Actions\SaveSupply;
use App\Domain\Aquarium\Actions\SendDueReminders;
use App\Domain\Aquarium\Data\ReminderData;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Notifications\LowStockNotice;
use App\Domain\Aquarium\Notifications\ReminderDueNotice;
use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Contracts\MarketingConsent;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Notifications\ResetPasswordNotice;
use App\Domain\IdentityAccess\Notifications\VerifyEmailNotice;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Actions\UpdateNotificationSettings;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Data\NotificationSettingsData;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\NotifyCityShopAlerts;
use App\Domain\Shops\Actions\RequestCityShopAlert;
use App\Domain\Shops\Data\CityShopAlertData;
use App\Domain\Shops\Events\LocationActivated;
use App\Domain\Shops\Models\Checkout;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Notifications\CityShopOpenedNotice;
use App\Domain\Shops\Notifications\OrderNotice;
use App\Livewire\Aquarium\TankReminders;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

afterEach(function (): void {
    Carbon::setTestNow();
});

function notifAcceptConsents(User $user, bool $newsletter = false): void
{
    app(AcceptConsents::class)->handle($user, $newsletter, '127.0.0.1');
}

function notifCreateCareEntry(string $legacyId = 'CH9001', string $name = 'Nawóz testowy'): void
{
    $batch = Batch::query()->active()->first() ?? Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'checksum' => sha1('notif-test-batch'),
        'files' => [],
        'counts' => ['care' => 1],
        'errors' => [],
        'activated_at' => now(),
    ]);

    $record = catalogRecord(Area::Care, $legacyId);
    Entry::firstOrCreate(
        ['batch_id' => $batch->id, 'record_id' => $record->id],
        [
            'position' => 1,
            'name_pl' => $name,
            'product_name' => $name,
            'fields' => ['produkt' => $name],
            'tokens' => [],
            'search_text' => strtolower($name),
        ],
    );
}

test('brama blokuje nietransakcyjne powiadomienie, gdy kategoria jest wyłączona', function (): void {
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 0, 0, 'Europe/Warsaw'));

    $user = aquarist();
    app(SaveNotificationPreference::class)->handle($user, Topic::CityShops, email: false);

    $result = app(NotificationGate::class)->send(
        $user,
        new CityShopOpenedNotice('Sklep Test', 'sklep-test', 'Białystok'),
        Topic::CityShops,
    );

    expect($result->isSkipped())->toBeTrue()
        ->and($result->reason)->toBe('preference_disabled');

    Notification::assertNotSentTo($user, CityShopOpenedNotice::class);
});

test('brama opóźnia nietransakcyjne powiadomienie do końca ciszy nocnej przed i po północy', function (): void {
    Notification::fake();

    $user = aquarist();
    $gate = app(NotificationGate::class);

    // 23:15 czasu polskiego -> opóźnienie do 08:00 następnego dnia czasu polskiego.
    $beforeMidnight = Carbon::create(2026, 12, 10, 23, 15, 0, 'Europe/Warsaw');
    Carbon::setTestNow($beforeMidnight);

    $first = $gate->send(
        $user,
        new CityShopOpenedNotice('Sklep Nocny', 'sklep-nocny', 'Białystok'),
        Topic::CityShops,
    );

    $expectedEnd = Carbon::create(2026, 12, 11, 8, 0, 0, 'Europe/Warsaw')->utc();
    expect($first->isDelayed())->toBeTrue()
        ->and($first->delayUntil?->equalTo($expectedEnd))->toBeTrue();

    Notification::assertSentTo(
        $user,
        CityShopOpenedNotice::class,
        static fn (CityShopOpenedNotice $notice): bool => $notice->delay instanceof DateTimeInterface
            && Carbon::instance($notice->delay)->equalTo($expectedEnd),
    );

    // 03:30 czasu polskiego -> opóźnienie do 08:00 tego samego dnia czasu polskiego.
    $afterMidnight = Carbon::create(2026, 12, 11, 3, 30, 0, 'Europe/Warsaw');
    Carbon::setTestNow($afterMidnight);

    $second = $gate->send(
        $user,
        new CityShopOpenedNotice('Sklep Poranny', 'sklep-poranny', 'Olsztyn'),
        Topic::CityShops,
    );

    expect($second->isDelayed())->toBeTrue()
        ->and($second->delayUntil?->equalTo($expectedEnd))->toBeTrue();
});

test('brama egzekwuje dzienny limit nietransakcyjnych i pozwala użytkownikowi go zmniejszyć', function (): void {
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 0, 0, 'Europe/Warsaw'));

    $user = aquarist();
    $gate = app(NotificationGate::class);

    // Domyślny limit to 3 (z SettingKey::NotificationPolicy).
    expect($gate->send($user, new CityShopOpenedNotice('S1', 's1', 'Miasto 1'), Topic::CityShops)->isDispatched())->toBeTrue();
    expect($gate->send($user, new CityShopOpenedNotice('S2', 's2', 'Miasto 2'), Topic::CityShops)->isDispatched())->toBeTrue();
    expect($gate->send($user, new CityShopOpenedNotice('S3', 's3', 'Miasto 3'), Topic::CityShops)->isDispatched())->toBeTrue();

    $fourth = $gate->send($user, new CityShopOpenedNotice('S4', 's4', 'Miasto 4'), Topic::CityShops);
    expect($fourth->isSkipped())->toBeTrue()
        ->and($fourth->reason)->toBe('daily_limit_reached');

    Notification::assertSentToTimes($user, CityShopOpenedNotice::class, 3);

    // Użytkownik zmniejsza limit do 1; następnego dnia przechodzi tylko 1 powiadomienie.
    app(UpdateNotificationSettings::class)->handle($user, new NotificationSettingsData(
        hasDailyLimit: true,
        dailyLimit: 1,
    ));

    Carbon::setTestNow(Carbon::create(2026, 12, 11, 12, 0, 0, 'Europe/Warsaw'));
    expect($gate->send($user, new CityShopOpenedNotice('S5', 's5', 'Miasto 5'), Topic::CityShops)->isDispatched())->toBeTrue();
    expect($gate->send($user, new CityShopOpenedNotice('S6', 's6', 'Miasto 6'), Topic::CityShops)->isSkipped())->toBeTrue();

    Notification::assertSentToTimes($user, CityShopOpenedNotice::class, 4);
});

test('przypomnienia, zapasy i nowy sklep w mieście korzystają ze wspólnej bramy e-mail', function (): void {
    Notification::fake();
    Carbon::setTestNow(Carbon::create(2026, 12, 10, 10, 0, 0, 'Europe/Warsaw'));

    notifCreateCareEntry('CH9001', 'Nawóz mikro');

    $user = aquarist(fishroom: true);
    $tank = tankFor($user);
    $tank->forceFill(['volume_liters' => 100])->save();

    app(CreateReminder::class)->handle($user, $tank->id, new ReminderData('water_change', 'Podmiana', '2026-12-10', ''));
    app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH9001',
        unit: 'ml',
        packageAmount: '100',
        doseAmount: '25',
        remainingAmount: '25',
        dosePerLiters: null,
        intervalDays: 2,
    ));

    // Domyślnie bez zgody w kontekście ani przypomnienia, ani zapasy nie wysyłają e-maili.
    expect(app(SendDueReminders::class)->handle())->toBe(0);
    Notification::assertNotSentTo($user, ReminderDueNotice::class);
    Notification::assertNotSentTo($user, LowStockNotice::class);

    // Po włączeniu obu kategorii e-mail, wysyłka idzie przez bramę.
    app(SaveNotificationPreference::class)->handle($user, Topic::Reminders, email: true);
    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, email: true);

    expect(app(SendDueReminders::class)->handle())->toBe(2);
    Notification::assertSentTo($user, ReminderDueNotice::class, static fn (ReminderDueNotice $n, array $channels): bool => in_array('mail', $channels, true));
    Notification::assertSentTo($user, LowStockNotice::class, static fn (LowStockNotice $n, array $channels): bool => in_array('mail', $channels, true));

    // Nowy sklep w mieście także przechodzi przez bramę (i respektuje wyłączoną preferencję).
    app(RequestCityShopAlert::class)->handle($user, new CityShopAlertData('Białystok'));
    app(SaveNotificationPreference::class)->handle($user, Topic::CityShops, email: false);
    app(NotifyCityShopAlerts::class)->handle(new LocationActivated(1, 'Sklep Test', 'sklep-test', 1, 'Białystok', 'bialystok'));
    Notification::assertNotSentTo($user, CityShopOpenedNotice::class);
});

test('powiadomienia transakcyjne zawsze są wysyłane, a niepilne respektują ciszę nocną', function (): void {
    Notification::fake();
    $night = Carbon::create(2026, 12, 10, 23, 0, 0, 'Europe/Warsaw');
    Carbon::setTestNow($night);

    $user = aquarist();
    $gate = app(NotificationGate::class);

    // Ustawiamy limit dzienny na 0, aby potwierdzić, że transakcyjne nie podlegają limitowi.
    app(UpdateNotificationSettings::class)->handle($user, new NotificationSettingsData(
        hasDailyLimit: true,
        dailyLimit: 0,
    ));

    // Bezpieczeństwo konta zawsze natychmiast bez opóźnienia (mimo ciszy nocnej i limitu 0).
    $resetToken = Password::createToken($user);
    $user->sendPasswordResetNotification($resetToken);

    $unverified = User::factory()->unverified()->create();
    app(UpdateNotificationSettings::class)->handle($unverified, new NotificationSettingsData(
        hasDailyLimit: true,
        dailyLimit: 0,
    ));
    $unverified->sendEmailVerificationNotification();

    Notification::assertSentTo($user, ResetPasswordNotice::class, static fn (ResetPasswordNotice $n): bool => $n->delay === null);
    Notification::assertSentTo($unverified, VerifyEmailNotice::class, static fn (VerifyEmailNotice $n): bool => $n->delay === null);

    [$shop, $owner, $location] = openShop();
    $checkout = Checkout::create([
        'user_id' => $user->id,
        'idempotency_key' => 'notif-test-checkout-1',
        'cart_hash' => hash('sha256', 'notif-test'),
        'business_date' => '2026-12-10',
        'orders_count' => 1,
        'submitted_at' => now(),
    ]);
    $order = Order::create([
        'checkout_id' => $checkout->id,
        'shop_id' => $shop->id,
        'location_id' => $location->id,
        'user_id' => $user->id,
        'state' => OrderState::Confirmed,
        'version' => 1,
        'total_grosze' => 2500,
    ]);

    // Pilne zamówienie (confirmed) idzie natychmiast bez opóźnienia.
    $urgent = new OrderNotice($order, 'confirmed');
    $urgentResult = $gate->send($user, $urgent, Topic::Orders, urgent: $urgent->isUrgent());
    expect($urgentResult->status)->toBe('sent')
        ->and($urgentResult->delayUntil)->toBeNull();

    // Niepilne zamówienie (ready) jest zawsze wysyłane (mimo limitu 0), ale opóźnione do końca ciszy nocnej.
    $nonUrgent = new OrderNotice($order, 'ready');
    $nonUrgentResult = $gate->send($user, $nonUrgent, Topic::Orders, urgent: $nonUrgent->isUrgent());
    $expectedMorning = Carbon::create(2026, 12, 11, 8, 0, 0, 'Europe/Warsaw')->utc();

    expect($nonUrgentResult->isDelayed())->toBeTrue()
        ->and($nonUrgentResult->delayUntil?->equalTo($expectedMorning))->toBeTrue();

    Notification::assertSentToTimes($user, OrderNotice::class, 2);
});

test('zgoda w kontekście pojawia się przy pierwszym przypomnieniu, zapasie z prognozą i prośbie Powiadom mnie, a nie przy rejestracji', function (): void {
    $this->get('/rejestracja/akwarysta')
        ->assertOk()
        ->assertDontSee('Czy wysyłać Ci e-mail, gdy');

    $user = aquarist(fishroom: true);
    notifAcceptConsents($user);
    $tank = tankFor($user);

    // 1. Przypomnienie (Livewire)
    Livewire::actingAs($user)
        ->test(TankReminders::class, ['tankId' => $tank->id])
        ->set('type', 'water_change')
        ->set('due_on', '2026-12-15')
        ->call('save')
        ->assertSet('askEmailConsent', true)
        ->assertSee('Czy wysyłać Ci e-mail, gdy zbliża się termin badania lub pracy w akwarium?')
        ->call('respondEmailConsent', true)
        ->assertSet('askEmailConsent', false);

    expect(app(Preferences::class)->allowsEmail($user->id, Topic::Reminders))->toBeTrue()
        ->and(app(Preferences::class)->hasEmailDecision($user->id, Topic::Reminders))->toBeTrue();

    // Drugie przypomnienie nie pyta ponownie.
    Livewire::actingAs($user)
        ->test(TankReminders::class, ['tankId' => $tank->id])
        ->set('type', 'water_test')
        ->set('due_on', '2026-12-18')
        ->call('save')
        ->assertSet('askEmailConsent', false);

    // 2. Zapas z prognozą vs bez prognozy
    notifCreateCareEntry('CH9002', 'Uzdatniacz');
    $this->actingAs($user)->post(route('aquarium.supplies.store'), [
        'tank' => $tank->id,
        'catalog_id' => 'CH9002',
        'unit' => 'ml',
        'package_amount' => '100',
        'dose_amount' => '5',
    ])->assertSessionMissing('ask_notification_consent');

    $this->actingAs($user)->post(route('aquarium.supplies.store'), [
        'tank' => $tank->id,
        'catalog_id' => 'CH9002',
        'unit' => 'ml',
        'package_amount' => '100',
        'dose_amount' => '5',
        'interval_days' => 7,
    ])->assertSessionHas('ask_notification_consent', 'low_stock');

    $this->actingAs($user)->post(route('account.notifications.consent'), [
        'topic' => 'low_stock',
        'allow' => '1',
    ])->assertRedirect();

    expect(app(Preferences::class)->allowsEmail($user->id, Topic::LowStock))->toBeTrue();

    // 3. Prośba „Powiadom mnie, gdy pojawi się sklep w moim mieście”
    $this->actingAs($user)->post(route('city-alerts.store'), [
        'city' => 'Białystok',
    ])->assertSessionHas('ask_notification_consent', 'city_shops');

    $this->actingAs($user)->post(route('account.notifications.consent'), [
        'topic' => 'city_shops',
        'allow' => '0',
    ])->assertRedirect();

    expect(app(Preferences::class)->allowsEmail($user->id, Topic::CityShops))->toBeFalse();
});

test('ekran w Moim koncie zapisuje kategorie, ciszę nocną, limit dzienny oraz zgodę marketingową', function (): void {
    $user = aquarist();
    notifAcceptConsents($user, newsletter: false);

    $this->actingAs($user)->get(route('account'))
        ->assertOk()
        ->assertSee('Powiadomienia e-mail, cisza nocna i limit dzienny');

    $this->actingAs($user)->get(route('account.notifications'))
        ->assertOk()
        ->assertSee('Dzienny limit powiadomień nietransakcyjnych')
        ->assertSee('Cisza nocna');

    $this->actingAs($user)->post(route('account.notifications.update'), [
        'categories' => [
            'reminders' => '1',
            'low_stock' => '1',
            'city_shops' => '0',
            'marketing' => '1',
        ],
        'quiet_hours_enabled' => '1',
        'quiet_hours_start' => '21:30',
        'quiet_hours_end' => '07:30',
        'daily_limit' => '2',
    ])->assertRedirect(route('account.notifications'));

    $prefs = app(Preferences::class);
    expect($prefs->allowsEmail($user->id, Topic::Reminders))->toBeTrue()
        ->and($prefs->allowsEmail($user->id, Topic::LowStock))->toBeTrue()
        ->and($prefs->allowsEmail($user->id, Topic::CityShops))->toBeFalse()
        ->and($prefs->allowsEmail($user->id, Topic::Marketing))->toBeTrue()
        ->and(app(MarketingConsent::class)->isGranted($user->id))->toBeTrue()
        ->and($prefs->userSettings($user->id)['quiet_hours_start'])->toBe('21:30')
        ->and($prefs->userSettings($user->id)['quiet_hours_end'])->toBe('07:30')
        ->and($prefs->effectiveDailyLimit($user->id))->toBe(2);

    // Próba przekroczenia limitu admina (domyślnie 3) daje błąd walidacji.
    $this->actingAs($user)->post(route('account.notifications.update'), [
        'daily_limit' => '10',
    ])->assertSessionHasErrors('daily_limit');
});

test('stopka e-maila ma link Zarządzaj powiadomieniami i jednoklikowe wypisanie podpisanym linkiem', function (): void {
    Carbon::setTestNow('2026-12-10 12:00:00');
    $user = aquarist();
    notifAcceptConsents($user, newsletter: true);
    app(SaveNotificationPreference::class)->handle($user, Topic::CityShops, email: true);

    $notice = new CityShopOpenedNotice('Sklep Test', 'sklep-test', 'Białystok');
    $html = (string) $notice->toMail($user)->render();
    $unsubscribeUrl = NotificationLinks::unsubscribeUrl($user->id, Topic::CityShops);

    expect($html)
        ->toContain('Zarządzaj powiadomieniami')
        ->toContain(route('account.notifications'))
        ->toContain('Wypisz się: Nowe sklepy w okolicy')
        ->toContain(e($unsubscribeUrl));

    // Kliknięcie podpisanego linku bez logowania wyłącza kategorię.
    $this->post($unsubscribeUrl)
        ->assertOk()
        ->assertSee('Wyłączono powiadomienia e-mail dla kategorii');

    expect(app(Preferences::class)->allowsEmail($user->id, Topic::CityShops))->toBeFalse();

    // Wypisanie z marketingu cofa także zgodę marketingową.
    $marketingUnsubscribeUrl = NotificationLinks::unsubscribeUrl($user->id, Topic::Marketing);
    $this->post($marketingUnsubscribeUrl)->assertOk();
    expect(app(Preferences::class)->allowsEmail($user->id, Topic::Marketing))->toBeFalse()
        ->and(app(MarketingConsent::class)->isGranted($user->id))->toBeFalse();

    // Niepodpisany link zwraca 403.
    $this->get("/powiadomienia/wypisz/{$user->id}/city_shops")->assertForbidden();

    // Kategoria transakcyjna zwraca 404 nawet z podpisem.
    $ordersUrl = NotificationLinks::unsubscribeUrl($user->id, Topic::Orders);
    $this->get($ordersUrl)->assertNotFound();
});

test('API v1 obsługuje GET i PATCH /api/v1/notification-preferences według tych samych reguł', function (): void {
    $this->getJson('/api/v1/notification-preferences')->assertUnauthorized();

    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 4,
    ]);

    $user = aquarist();
    notifAcceptConsents($user, newsletter: false);
    $token = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon testowy'))->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/notification-preferences')
        ->assertOk()
        ->assertJsonPath('data.categories.reminders.email', false)
        ->assertJsonPath('data.categories.orders.transactional', true)
        ->assertJsonPath('data.categories.orders.email', true)
        ->assertJsonPath('data.categories.marketing.marketing_consent_granted', false)
        ->assertJsonPath('data.quiet_hours.enabled', true)
        ->assertJsonPath('data.quiet_hours.start', '22:00')
        ->assertJsonPath('data.quiet_hours.end', '08:00')
        ->assertJsonPath('data.daily_limit.limit', 4)
        ->assertJsonPath('data.daily_limit.max_limit', 4);

    $this->withToken($token)
        ->patchJson('/api/v1/notification-preferences', [
            'categories' => [
                'reminders' => ['email' => true],
                'low_stock' => true,
                'marketing' => ['email' => true],
            ],
            'quiet_hours' => [
                'enabled' => true,
                'start' => '23:00',
                'end' => '07:00',
            ],
            'daily_limit' => 2,
        ])
        ->assertOk()
        ->assertJsonPath('data.categories.reminders.email', true)
        ->assertJsonPath('data.categories.low_stock.email', true)
        ->assertJsonPath('data.categories.marketing.email', true)
        ->assertJsonPath('data.categories.marketing.marketing_consent_granted', true)
        ->assertJsonPath('data.quiet_hours.start', '23:00')
        ->assertJsonPath('data.quiet_hours.end', '07:00')
        ->assertJsonPath('data.daily_limit.limit', 2);

    // Próba wyłączenia kategorii transakcyjnej -> 422 (koperta ApiError).
    $ordersError = $this->withToken($token)
        ->patchJson('/api/v1/notification-preferences', [
            'categories' => [
                'orders' => ['email' => false],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');
    expect($ordersError->json('error.details'))->toHaveKey('categories.orders');

    // Próba ustawienia limitu powyżej limitu admina (4) -> 422 (koperta ApiError).
    $limitError = $this->withToken($token)
        ->patchJson('/api/v1/notification-preferences', [
            'daily_limit' => 5,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');
    expect($limitError->json('error.details'))->toHaveKey('daily_limit');
});
