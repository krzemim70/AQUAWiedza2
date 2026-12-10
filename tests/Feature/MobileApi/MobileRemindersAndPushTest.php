<?php

use App\Domain\Aquarium\Actions\CreateReminder;
use App\Domain\Aquarium\Actions\SaveJournalEntry;
use App\Domain\Aquarium\Actions\SaveSupply;
use App\Domain\Aquarium\Actions\SendDueReminders;
use App\Domain\Aquarium\Actions\SendLowStockNotices;
use App\Domain\Aquarium\Data\JournalEntryData;
use App\Domain\Aquarium\Data\ReminderData;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Models\JournalEntry;
use App\Domain\Aquarium\Models\Livestock;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\ReminderOccurrence;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Notifications\ReminderDueNotice;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Data\NotificationDispatchResult;
use App\Domain\Notifications\ExpoPushChannel;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Notifications\Models\MobilePushPlatform;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Models\User;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

afterEach(fn () => Carbon::setTestNow());

function api6MobileToken(User $user, string $device = 'Telefon API6'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

it('requires authentication on all reminder, journal and push device endpoints and returns 404 for foreign resources', function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');
    $owner = aquarist(fishroom: true);
    $tank = tankFor($owner, 'Zbiornik właściciela');
    $reminder = app(CreateReminder::class)->handle(
        $owner,
        $tank->id,
        new ReminderData('water_change', 'Podmiana', '2026-12-15', '7'),
    );
    $occurrence = $reminder->occurrences()->sole();
    $entry = app(SaveJournalEntry::class)->handle(
        $owner,
        $tank->id,
        new JournalEntryData('2026-12-10', 'Wpis testowy'),
    );
    $ownerToken = api6MobileToken($owner);
    $deviceId = (int) $this->withToken($ownerToken)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExponentPushToken[owner-device-001]',
            'platform' => 'ios',
            'device_name' => 'iPhone 15',
        ])
        ->assertCreated()
        ->json('data.id');

    // Gość bez tokenu dostaje 401 na wszystkich punktach końcowych (czyścimy nagłówek Authorization z wcześniejszego withToken).
    $this->flushHeaders();
    $this->getJson('/api/v1/reminders')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/reminders', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/reminders/suggestions?tank_id='.$tank->id)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}/reminders")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson("/api/v1/tanks/{$tank->id}/reminders", [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}/reminder-suggestions")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->patchJson("/api/v1/reminders/{$reminder->id}", [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson("/api/v1/reminders/{$reminder->id}/complete")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson("/api/v1/reminders/occurrences/{$occurrence->id}/complete")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson("/api/v1/reminders/{$reminder->id}")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}/journal")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson("/api/v1/tanks/{$tank->id}/journal", [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson("/api/v1/tanks/{$tank->id}/journal/{$entry->id}")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/push/devices')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/push/devices', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson('/api/v1/push/devices')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson("/api/v1/push/devices/{$deviceId}")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');

    // Cudze zasoby zawsze zwracają 404 resource_not_found (zarówno dla Free, jak i Pro).
    foreach ([aquarist(fishroom: false), aquarist(fishroom: true)] as $intruder) {
        $token = api6MobileToken($intruder);

        $this->withToken($token)->getJson('/api/v1/reminders?tank_id='.$tank->id)->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->postJson('/api/v1/reminders', [
            'tank_id' => $tank->id,
            'type' => 'water_test',
            'due_on' => '2026-12-20',
        ])->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->getJson('/api/v1/reminders/suggestions?tank_id='.$tank->id)->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->getJson("/api/v1/tanks/{$tank->id}/reminder-suggestions")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->patchJson("/api/v1/reminders/{$reminder->id}", ['label' => 'Obcy'])->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->postJson("/api/v1/reminders/{$reminder->id}/complete")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->postJson("/api/v1/reminders/occurrences/{$occurrence->id}/complete")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->deleteJson("/api/v1/reminders/{$reminder->id}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->getJson("/api/v1/tanks/{$tank->id}/journal")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->postJson("/api/v1/tanks/{$tank->id}/journal", [
            'entry_date' => '2026-12-10',
            'content' => 'Obcy wpis',
        ])->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->deleteJson("/api/v1/tanks/{$tank->id}/journal/{$entry->id}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
        $this->withToken($token)->deleteJson("/api/v1/push/devices/{$deviceId}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
    }

    expect(Reminder::find($reminder->id))->not->toBeNull()
        ->and(JournalEntry::find($entry->id))->not->toBeNull()
        ->and(MobilePushDevice::find($deviceId))->not->toBeNull();
});

it('filters calendar reminders by tank and date range, enforces Free limit and validates upper bounds', function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');

    // Konto Free: limit 3 aktywnych przypomnień z ustawienia PRO1.
    $free = aquarist(fishroom: false);
    $freeTank = tankFor($free, 'Salon');
    $freeToken = api6MobileToken($free);

    foreach (['2026-12-12', '2026-12-20', '2027-02-15'] as $idx => $dueOn) {
        $this->withToken($freeToken)
            ->postJson('/api/v1/reminders', [
                'tank_id' => $freeTank->id,
                'type' => 'water_test',
                'label' => 'Test #'.($idx + 1),
                'due_on' => $dueOn,
            ])
            ->assertCreated();
    }

    // Czwarte przypomnienie zablokowane przez limit Free.
    $this->withToken($freeToken)
        ->postJson('/api/v1/reminders', [
            'tank_id' => $freeTank->id,
            'type' => 'water_change',
            'due_on' => '2026-12-22',
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'reminder_limit');

    // Zakres dat kalendarza zwraca także terminy spoza domyślnego 30-dniowego horyzontu.
    $this->withToken($freeToken)
        ->getJson('/api/v1/reminders?from=2027-02-01&to=2027-02-28')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.due_on', '2027-02-15')
        ->assertJsonPath('meta.active_count', 3)
        ->assertJsonPath('meta.reminder_limit', 3);

    // Walidacja zakresu dat i górnych limitów długości/liczb.
    $this->withToken($freeToken)
        ->postJson('/api/v1/reminders', [
            'tank_id' => $freeTank->id,
            'type' => 'water_test',
            'due_on' => '1999-12-31',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['due_on']]]);

    $this->withToken($freeToken)
        ->postJson('/api/v1/reminders', [
            'tank_id' => $freeTank->id,
            'type' => 'water_test',
            'due_on' => '2027-12-15',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['details' => ['due_on']]]);

    $this->withToken($freeToken)
        ->postJson('/api/v1/reminders', [
            'tank_id' => $freeTank->id,
            'type' => 'water_test',
            'label' => str_repeat('a', 101),
            'due_on' => '2026-12-15',
            'interval_days' => 366,
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['label', 'interval_days']]]);

    $this->withToken($freeToken)
        ->getJson('/api/v1/reminders?from=2026-12-20&to=2026-12-10')
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['to']]]);

    // Konto Pro: wiele zbiorników i filtrowanie po tank_id bez limitu przypomnień.
    $pro = aquarist(fishroom: true);
    $tankA = tankFor($pro, 'Akwarium A');
    $tankB = tankFor($pro, 'Akwarium B');
    $proToken = api6MobileToken($pro);

    $this->withToken($proToken)->postJson('/api/v1/reminders', [
        'tank_id' => $tankA->id,
        'type' => 'water_change',
        'due_on' => '2026-12-15',
    ])->assertCreated();

    $createdB = $this->withToken($proToken)->postJson('/api/v1/reminders', [
        'tank_id' => $tankB->id,
        'type' => 'filter_cleaning',
        'due_on' => '2026-12-16',
    ])->assertCreated();

    $this->withToken($proToken)
        ->getJson('/api/v1/reminders?tank_id='.$tankB->id.'&from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.tank_id', $tankB->id)
        ->assertJsonPath('meta.reminder_limit', null);

    // Edycja i usunięcie przypomnienia.
    $reminderBId = (int) $createdB->json('data.id');
    $this->withToken($proToken)
        ->patchJson("/api/v1/reminders/{$reminderBId}", [
            'label' => 'Czyszczenie kubła',
            'due_on' => '2026-12-18',
            'version' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('data.label', 'Czyszczenie kubła')
        ->assertJsonPath('data.due_on', '2026-12-18')
        ->assertJsonPath('data.version', 2);

    $this->withToken($proToken)
        ->deleteJson("/api/v1/reminders/{$reminderBId}")
        ->assertOk()
        ->assertJsonPath('data.cancelled', true);
});

it('completes reminders idempotently with Idempotency-Key without duplicating execution', function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');
    $user = aquarist(fishroom: true);
    $tank = tankFor($user);
    $token = api6MobileToken($user);

    $created = $this->withToken($token)
        ->postJson('/api/v1/reminders', [
            'tank_id' => $tank->id,
            'type' => 'water_test',
            'label' => 'Test NO3',
            'due_on' => '2026-12-10',
            'interval_days' => 7,
        ])
        ->assertCreated();

    $reminderId = (int) $created->json('data.id');
    $firstOccId = (int) $created->json('data.occurrence_id');

    // Pierwsze wywołanie z Idempotency-Key kończy pierwsze wystąpienie i planuje kolejne (+7 dni).
    $first = $this->withToken($token)
        ->withHeader('Idempotency-Key', 'complete-op-001')
        ->postJson("/api/v1/reminders/{$reminderId}/complete")
        ->assertOk()
        ->assertJsonPath('data.completed', true)
        ->assertJsonPath('data.idempotent_replay', false)
        ->assertJsonPath('data.occurrence.id', $firstOccId)
        ->assertJsonPath('data.occurrence.state', ReminderOccurrence::DONE)
        ->assertJsonPath('data.next_occurrence.due_on', '2026-12-17');

    $secondOccId = (int) $first->json('data.next_occurrence.id');

    // Powtórka tego samego żądania z tym samym Idempotency-Key nie wykonuje kolejnego wystąpienia.
    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'complete-op-001')
        ->postJson("/api/v1/reminders/{$reminderId}/complete")
        ->assertOk()
        ->assertJsonPath('data.completed', true)
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonPath('data.occurrence.id', $firstOccId)
        ->assertJsonPath('data.next_occurrence.id', $secondOccId)
        ->assertJsonPath('data.next_occurrence.due_on', '2026-12-17');

    expect(ReminderOccurrence::where('reminder_id', $reminderId)->where('state', ReminderOccurrence::DONE)->count())->toBe(1)
        ->and(ReminderOccurrence::where('reminder_id', $reminderId)->where('state', ReminderOccurrence::PENDING)->count())->toBe(1);

    // Ponowienie po ID wystąpienia z tym samym Idempotency-Key również nie dubluje wykonania.
    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'complete-op-001')
        ->postJson("/api/v1/reminders/occurrences/{$secondOccId}/complete")
        ->assertOk()
        ->assertJsonPath('data.idempotent_replay', true)
        ->assertJsonPath('data.occurrence.id', $firstOccId);

    expect(ReminderOccurrence::where('reminder_id', $reminderId)->where('state', ReminderOccurrence::DONE)->count())->toBe(1);

    // Nowy Idempotency-Key wykonuje drugie wystąpienie i tworzy trzecie (+7 dni).
    $this->withToken($token)
        ->withHeader('Idempotency-Key', 'complete-op-002')
        ->postJson("/api/v1/reminders/occurrences/{$secondOccId}/complete")
        ->assertOk()
        ->assertJsonPath('data.idempotent_replay', false)
        ->assertJsonPath('data.occurrence.id', $secondOccId)
        ->assertJsonPath('data.next_occurrence.due_on', '2026-12-24');

    expect(ReminderOccurrence::where('reminder_id', $reminderId)->where('state', ReminderOccurrence::DONE)->count())->toBe(2)
        ->and(ReminderOccurrence::where('reminder_id', $reminderId)->where('state', ReminderOccurrence::PENDING)->count())->toBe(1);
});

it('returns measurement reminder suggestions only in Pro and only with knowledge base evidence', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    Carbon::setTestNow('2026-12-10 12:00:00');

    // Konto Free nie ma dostępu do podpowiedzi przypomnień.
    $free = aquarist(fishroom: false);
    $freeTank = tankFor($free);
    $freeToken = api6MobileToken($free);

    $this->withToken($freeToken)
        ->getJson("/api/v1/tanks/{$freeTank->id}/reminder-suggestions")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required');

    $this->withToken($freeToken)
        ->getJson('/api/v1/reminders/suggestions?tank_id='.$freeTank->id)
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required');

    // Konto Pro bez obsady (brak dowodu w bazie wiedzy) dostaje pustą listę podpowiedzi mimo skrajnego odczytu.
    $pro = aquarist(fishroom: true);
    $tank = tankFor($pro);
    $proToken = api6MobileToken($pro);

    measure($pro, $tank->id, ['ph' => '8.5', 'temp_c' => '25.0']);

    $this->withToken($proToken)
        ->getJson('/api/v1/reminders/suggestions?tank_id='.$tank->id)
        ->assertOk()
        ->assertJsonPath('data', []);

    // Dodanie gatunku z bazy wiedzy (FN0029: pH 6.8-7.5, temp. 22-25,5 C) i odczyt w zakresie -> brak podpowiedzi testu wody.
    Livestock::create(['tank_id' => $tank->id, 'area' => Area::Fauna, 'catalog_id' => 'FN0029', 'quantity' => 6]);
    measure($pro, $tank->id, ['ph' => '7.1', 'temp_c' => '24.0'], now()->addMinute());

    $inRange = $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$tank->id}/reminder-suggestions")
        ->assertOk();

    $inRangeTypes = array_column($inRange->json('data'), 'type');
    expect($inRangeTypes)->not->toContain('water_test');

    // Odczyt pH poza zakresem katalogowym dla obsady -> podpowiedź water_test z jawnym dowodem z bazy wiedzy.
    measure($pro, $tank->id, ['ph' => '7.9', 'temp_c' => '24.0'], now()->addMinutes(2));

    $outOfRange = $this->withToken($proToken)
        ->getJson('/api/v1/reminders/suggestions?tank_id='.$tank->id)
        ->assertOk();

    $waterTestHint = collect($outOfRange->json('data'))->firstWhere('type', 'water_test');
    expect($waterTestHint)->not->toBeNull()
        ->and($waterTestHint['sources'])->not->toBeEmpty()
        ->and($waterTestHint['sources'][0]['evidence']['record_id'])->toBe('FN0029')
        ->and($waterTestHint['sources'][0]['evidence']['column'])->toBe('pH')
        ->and($waterTestHint['sources'][0]['evidence']['value'])->not->toBe('');
});

it('handles tank journal with pagination, Pro gating and read-only mode after Pro ends', function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');

    // Użytkownik Free bez wcześniejszych wpisów nie ma dostępu do dziennika.
    $free = aquarist(fishroom: false);
    $freeTank = tankFor($free);
    $freeToken = api6MobileToken($free);

    $this->withToken($freeToken)
        ->getJson("/api/v1/tanks/{$freeTank->id}/journal")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required');

    $this->withToken($freeToken)
        ->postJson("/api/v1/tanks/{$freeTank->id}/journal", [
            'entry_date' => '2026-12-10',
            'content' => 'Próba w Free',
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required');

    // Użytkownik Pro dodaje wpisy i przegląda je z paginacją.
    $pro = aquarist(fishroom: true);
    $proTank = tankFor($pro);
    $proToken = api6MobileToken($pro);

    $first = $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '2026-12-08',
            'content' => 'Wpis 1',
        ])
        ->assertCreated();
    $second = $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '2026-12-09',
            'content' => 'Wpis 2',
        ])
        ->assertCreated();
    $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '2026-12-10',
            'content' => 'Wpis 3',
        ])
        ->assertCreated();

    // Walidacja daty (po 2000-01-01, nie z dalekiej przyszłości) i długości treści.
    $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '1999-12-31',
            'content' => 'Zbyt stara data',
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['entry_date']]]);

    $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '2027-06-01',
            'content' => 'Data z przyszłości',
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['entry_date']]]);

    $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '2026-12-10',
            'content' => str_repeat('x', 5001),
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['content']]]);

    $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/journal?per_page=2&page=1")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.content', 'Wpis 3')
        ->assertJsonPath('data.1.content', 'Wpis 2')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.per_page', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.read_only', false)
        ->assertJsonPath('meta.can_add', true);

    $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/journal?per_page=2&page=2")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.content', 'Wpis 1');

    // Po zakończeniu Pro dziennik pozostaje tylko do odczytu (dane zostają, dodawanie zablokowane, usuwanie własnego wpisu działa).
    $pro->forceFill(['fishroom_ends_at' => now()->subDay()])->save();

    $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/journal")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('meta.read_only', true)
        ->assertJsonPath('meta.can_add', false);

    $this->withToken($proToken)
        ->postJson("/api/v1/tanks/{$proTank->id}/journal", [
            'entry_date' => '2026-12-10',
            'content' => 'Nowy po końcu Pro',
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required');

    $firstId = (int) $first->json('data.id');
    $secondId = (int) $second->json('data.id');

    $this->withToken($proToken)
        ->deleteJson("/api/v1/tanks/{$proTank->id}/journal/{$firstId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(JournalEntry::find($firstId))->toBeNull()
        ->and(JournalEntry::find($secondId))->not->toBeNull();
});

it('registers, unregisters and cleans up mobile push devices on logout and account deletion', function (): void {
    $user = aquarist();
    $tokenA = api6MobileToken($user, 'Telefon A');
    $tokenB = api6MobileToken($user, 'Telefon B');

    // Walidacja niepoprawnego tokenu Expo i platformy.
    $this->withToken($tokenA)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'niepoprawny-token',
            'platform' => 'windows',
            'device_name' => 'PC',
        ])
        ->assertUnprocessable()
        ->assertJsonStructure(['error' => ['details' => ['expo_token', 'platform']]]);

    // Rejestracja dwóch urządzeń powiązanych z osobnymi tokenami API.
    $deviceA = $this->withToken($tokenA)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExponentPushToken[device-token-A]',
            'platform' => MobilePushPlatform::Ios->value,
            'device_name' => 'iPhone 15',
        ])
        ->assertCreated()
        ->assertJsonPath('data.platform', 'ios')
        ->assertJsonPath('data.device_name', 'iPhone 15');

    $deviceAId = (int) $deviceA->json('data.id');

    // Ponowna rejestracja tego samego tokenu aktualizuje wiersz (200, bez duplikatu).
    $this->withToken($tokenA)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExponentPushToken[device-token-A]',
            'platform' => MobilePushPlatform::Ios->value,
            'device_name' => 'iPhone 15 Pro',
        ])
        ->assertOk()
        ->assertJsonPath('data.id', $deviceAId)
        ->assertJsonPath('data.device_name', 'iPhone 15 Pro');

    $deviceB = $this->withToken($tokenB)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExpoPushToken[device-token-B]',
            'platform' => MobilePushPlatform::Android->value,
            'device_name' => 'Pixel 9',
        ])
        ->assertCreated();

    $deviceBId = (int) $deviceB->json('data.id');

    $this->withToken($tokenA)
        ->getJson('/api/v1/push/devices')
        ->assertOk()
        ->assertJsonCount(2, 'data');

    // Wylogowanie urządzenia A usuwa jego token push, ale zachowuje urządzenie B.
    $this->withToken($tokenA)
        ->postJson('/api/v1/auth/logout')
        ->assertOk()
        ->assertJsonPath('data.logged_out', true);

    expect(MobilePushDevice::find($deviceAId))->toBeNull()
        ->and(MobilePushDevice::find($deviceBId))->not->toBeNull();

    // Wyrejestrowanie pojedynczego urządzenia i ponowna rejestracja przed usunięciem konta.
    $this->withToken($tokenB)
        ->deleteJson("/api/v1/push/devices/{$deviceBId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(MobilePushDevice::where('user_id', $user->id)->count())->toBe(0);

    $this->withToken($tokenB)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExpoPushToken[device-token-B-again]',
            'platform' => MobilePushPlatform::Android->value,
            'device_name' => 'Pixel 9',
        ])
        ->assertCreated();

    expect(MobilePushDevice::where('user_id', $user->id)->count())->toBe(1);

    // Usunięcie konta czyści wszystkie tokeny push użytkownika.
    $this->withToken($tokenB)
        ->deleteJson('/api/v1/me', ['current_password' => 'password'])
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(MobilePushDevice::where('user_id', $user->id)->count())->toBe(0);
});

it('sends Expo push through NotificationGate respecting disabled flag, quiet hours, daily limit and preferences', function (): void {
    Http::preventStrayRequests();
    $expoUrl = 'https://push.example.test/api/v2/push/send';
    Http::fake([
        $expoUrl => Http::response(['data' => ['status' => 'ok', 'id' => 'ticket-1']], 200),
    ]);

    // 10:00 czasu lokalnego (poza ciszą nocną 22:00-08:00 i po reminder_hour = 8).
    Carbon::setTestNow('2026-12-10 09:00:00');

    $user = aquarist(fishroom: true);
    $tank = tankFor($user, 'Salon');
    $token = api6MobileToken($user);

    app(SaveNotificationPreference::class)->handle($user, Topic::Reminders, email: false, push: true);
    $this->withToken($token)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExponentPushToken[push-gate-001]',
            'platform' => 'android',
            'device_name' => 'Pixel 8',
        ])
        ->assertCreated();

    app(CreateReminder::class)->handle(
        $user,
        $tank->id,
        new ReminderData('water_test', 'Test KH', '2026-12-10'),
    );

    // Domyślnie SettingKey::MobilePush ma enabled = false -> brak jakiejkolwiek wysyłki HTTP.
    expect(app(SendDueReminders::class)->handle())->toBe(0);
    Http::assertNothingSent();

    // Po włączeniu kanału w ustawieniach admina wysyłka trafia na skonfigurowany adres Expo Push API.
    shopSetting(SettingKey::MobilePush, [
        'enabled' => true,
        'expo_api_url' => $expoUrl,
        'timeout_seconds' => 5,
    ]);
    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 2,
    ]);

    expect(app(SendDueReminders::class)->handle())->toBe(1);
    Http::assertSentCount(1);
    Http::assertSent(static function (HttpClientRequest $request) use ($expoUrl): bool {
        return $request->url() === $expoUrl
            && $request['to'] === 'ExponentPushToken[push-gate-001]'
            && str_contains((string) $request['title'], 'Salon')
            && $request['body'] === 'Test KH';
    });

    // Limit dzienny (2/dzień): druga wysyłka przechodzi, trzecia zostaje pominięta bez żądania HTTP.
    $gate = app(NotificationGate::class);
    $second = $gate->send(
        $user,
        new ReminderDueNotice([['tank_id' => $tank->id, 'tank_name' => 'Salon', 'title' => 'Drugi test']]),
        Topic::Reminders,
        allowPushOnly: true,
    );
    expect($second->status)->toBe(NotificationDispatchResult::SENT);
    Http::assertSentCount(2);

    $third = $gate->send(
        $user,
        new ReminderDueNotice([['tank_id' => $tank->id, 'tank_name' => 'Salon', 'title' => 'Trzeci test']]),
        Topic::Reminders,
        allowPushOnly: true,
    );
    expect($third->isSkipped())->toBeTrue()
        ->and($third->reason)->toBe('daily_limit_reached');
    Http::assertSentCount(2);

    // Cisza nocna (23:00 w Europe/Warsaw = 22:00 UTC): NotificationGate opóźnia wysyłkę do 08:00 następnego dnia.
    Notification::fake();
    $quietMoment = Carbon::parse('2026-12-10 23:00:00', 'Europe/Warsaw');
    $expectedDelay = Carbon::parse('2026-12-11 08:00:00', 'Europe/Warsaw')->utc();

    $delayed = $gate->send(
        $user,
        new ReminderDueNotice([['tank_id' => $tank->id, 'tank_name' => 'Salon', 'title' => 'Nocne przypomnienie']]),
        Topic::Reminders,
        now: $quietMoment,
        allowPushOnly: true,
    );

    expect($delayed->isDelayed())->toBeTrue()
        ->and($delayed->delayUntil?->equalTo($expectedDelay))->toBeTrue();

    Notification::assertSentTo(
        $user,
        ReminderDueNotice::class,
        static function (ReminderDueNotice $notification, array $channels) use ($expectedDelay): bool {
            return in_array(ExpoPushChannel::class, $channels, true)
                && $notification->delay instanceof DateTimeInterface
                && Carbon::instance($notification->delay)->equalTo($expectedDelay);
        },
    );

    // Wyłączona preferencja push blokuje wysyłkę w NotificationGate.
    app(SaveNotificationPreference::class)->handle($user, Topic::Reminders, email: false, push: false);
    $disabledPref = $gate->send(
        $user,
        new ReminderDueNotice([['tank_id' => $tank->id, 'tank_name' => 'Salon', 'title' => 'Po wyłączeniu']]),
        Topic::Reminders,
        now: Carbon::parse('2026-12-12 10:00:00', 'Europe/Warsaw'),
        allowPushOnly: true,
    );
    expect($disabledPref->isSkipped())->toBeTrue()
        ->and($disabledPref->reason)->toBe('preference_disabled');
});

it('removes stale Expo push device when Expo API reports DeviceNotRegistered', function (): void {
    Http::preventStrayRequests();
    $expoUrl = 'https://push.example.test/api/v2/push/send';
    Http::fake([
        $expoUrl => Http::response([
            'data' => [
                'status' => 'error',
                'message' => 'Device is not registered.',
                'details' => ['error' => 'DeviceNotRegistered'],
            ],
        ], 200),
    ]);

    Carbon::setTestNow('2026-12-10 09:00:00');
    shopSetting(SettingKey::MobilePush, [
        'enabled' => true,
        'expo_api_url' => $expoUrl,
        'timeout_seconds' => 5,
    ]);

    $user = aquarist();
    $tank = tankFor($user);
    $token = api6MobileToken($user);
    app(SaveNotificationPreference::class)->handle($user, Topic::Reminders, email: false, push: true);

    $deviceId = (int) $this->withToken($token)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExponentPushToken[expired-device-001]',
            'platform' => 'ios',
            'device_name' => 'Stary iPhone',
        ])
        ->assertCreated()
        ->json('data.id');

    app(NotificationGate::class)->send(
        $user,
        new ReminderDueNotice([['tank_id' => $tank->id, 'tank_name' => 'Salon', 'title' => 'Test']]),
        Topic::Reminders,
        allowPushOnly: true,
    );

    Http::assertSentCount(1);
    expect(MobilePushDevice::find($deviceId))->toBeNull();
});

it('sends exactly one low-stock notification per restock episode until the supply is restocked again', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    Http::preventStrayRequests();
    $expoUrl = 'https://push.example.test/api/v2/push/send';
    Http::fake([
        $expoUrl => Http::response(['data' => ['status' => 'ok', 'id' => 'low-stock-ticket']], 200),
    ]);

    Carbon::setTestNow('2026-12-10 09:00:00');
    shopSetting(SettingKey::MobilePush, [
        'enabled' => true,
        'expo_api_url' => $expoUrl,
        'timeout_seconds' => 5,
    ]);
    shopSetting(SettingKey::Supplies, [
        'tank' => 5,
        'fishroom' => null,
        'low_stock_lead_days' => 14,
    ]);
    shopSetting(SettingKey::NotificationPolicy, [
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '08:00',
        'daily_limit' => 10,
    ]);

    $user = aquarist();
    $tank = tankFor($user, 'Roślinne');
    $tank->update(['volume_liters' => 100]);
    $token = api6MobileToken($user);

    app(SaveNotificationPreference::class)->handle($user, Topic::LowStock, email: false, push: true);
    $this->withToken($token)
        ->postJson('/api/v1/push/devices', [
            'expo_token' => 'ExponentPushToken[low-stock-device]',
            'platform' => 'android',
            'device_name' => 'Pixel 9',
        ])
        ->assertCreated();

    // Zapas z niskim stanem: 10 ml, dawka 5 ml co 3 dni => ~6 dni do końca (<= 14 dni).
    $supply = app(SaveSupply::class)->handle($user, $tank->id, new SupplyData(
        catalogId: 'CH0089',
        unit: 'ml',
        packageAmount: '250',
        doseAmount: '5',
        remainingAmount: '10',
        dosePerLiters: null,
        intervalDays: 3,
    ));

    $localNow = Carbon::parse('2026-12-10 10:00:00', 'Europe/Warsaw');

    // Pierwszy przebieg wysyła jedno powiadomienie dla epizodu początkowego.
    expect(app(SendLowStockNotices::class)->handle($localNow))->toBe(1);
    Http::assertSentCount(1);

    // Kolejny przebieg (także kolejnego dnia i po użyciu dawki) nie powtarza powiadomienia.
    expect(app(SendLowStockNotices::class)->handle($localNow->copy()->addDay()))->toBe(0);
    $this->withToken($token)
        ->postJson("/api/v1/supplies/{$supply->id}/events", [
            'kind' => 'use',
            'idempotency_key' => 'low-stock-use-1',
        ])
        ->assertCreated();
    expect(app(SendLowStockNotices::class)->handle($localNow->copy()->addDays(2)))->toBe(0);
    Http::assertSentCount(1);

    // Uzupełnienie zapasu (nowe opakowanie) rozpoczyna nowy epizod.
    $this->withToken($token)
        ->postJson("/api/v1/supplies/{$supply->id}/events", [
            'kind' => 'restock',
            'idempotency_key' => 'low-stock-restock-1',
        ])
        ->assertCreated();

    // Gdy zapas jest pełny (po uzupełnieniu), brak powiadomienia.
    expect(app(SendLowStockNotices::class)->handle($localNow->copy()->addDays(3)))->toBe(0);
    Http::assertSentCount(1);

    // Po ponownym spadku do niskiego stanu w nowym epizodzie przychodzi dokładnie jedno nowe powiadomienie.
    TankSupply::whereKey($supply->id)->update([
        'remaining_amount' => '10.00',
        'balance_at' => $localNow->copy()->addDays(4)->utc(),
    ]);

    expect(app(SendLowStockNotices::class)->handle($localNow->copy()->addDays(4)))->toBe(1);
    Http::assertSentCount(2);

    // Ponowne uruchomienie bez kolejnego uzupełnienia znów nie dubluje powiadomienia.
    expect(app(SendLowStockNotices::class)->handle($localNow->copy()->addDays(5)))->toBe(0);
    Http::assertSentCount(2);
    expect(DB::table('tank_supply_low_stock_notices')->where('supply_id', $supply->id)->count())->toBe(2);
});
