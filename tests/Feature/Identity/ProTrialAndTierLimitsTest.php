<?php

use App\Domain\Advisor\Models\AssistantDailyUsage;
use App\Domain\Aquarium\Actions\AddToLivestock;
use App\Domain\Aquarium\Actions\ArchiveSupply;
use App\Domain\Aquarium\Actions\CancelReminder;
use App\Domain\Aquarium\Actions\ChangePlanItem;
use App\Domain\Aquarium\Actions\CompleteReminder;
use App\Domain\Aquarium\Actions\CreatePlan;
use App\Domain\Aquarium\Actions\CreateReminder;
use App\Domain\Aquarium\Actions\DeletePlan;
use App\Domain\Aquarium\Actions\DeleteTank;
use App\Domain\Aquarium\Actions\ListMeasurements;
use App\Domain\Aquarium\Actions\RecordSupplyEvent;
use App\Domain\Aquarium\Actions\SaveEquipment;
use App\Domain\Aquarium\Actions\SaveMeasurement;
use App\Domain\Aquarium\Actions\SaveSupply;
use App\Domain\Aquarium\Actions\UpdateReminder;
use App\Domain\Aquarium\Actions\UpdateSupply;
use App\Domain\Aquarium\Actions\UpdateTank;
use App\Domain\Aquarium\Data\EquipmentData;
use App\Domain\Aquarium\Data\LivestockData;
use App\Domain\Aquarium\Data\MeasurementData;
use App\Domain\Aquarium\Data\PlanData;
use App\Domain\Aquarium\Data\ReminderData;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Data\SupplyEventData;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Data\UpdateSupplyData;
use App\Domain\Aquarium\Models\Measurement;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\SupplyEventKind;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\IdentityAccess\Actions\ExportAccount;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Models\AccessChange;
use App\Domain\IdentityAccess\Models\AccessChangeKind;
use App\Domain\IdentityAccess\Models\Tier;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Livewire\Aquarium\MeasurementHistory;
use App\Livewire\Aquarium\TankForm;
use App\Livewire\Aquarium\TankIndex;
use App\Livewire\Aquarium\TankReminders;
use App\Livewire\Aquarium\TankSupplies;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

afterEach(fn () => Carbon::setTestNow());

function pro1MobileToken(User $user, string $device = 'Telefon PRO1'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

describe('admin settings for Free/Pro limits and trial', function () {
    it('exposes accepted defaults in settings, bootstrap API and /api/v1/me', function () {
        $settings = app(Settings::class);

        expect($settings->get(SettingKey::ProTrialDays))->toBe(14)
            ->and($settings->get(SettingKey::MeasurementHistoryDays))->toBe(['tank' => 30, 'fishroom' => null])
            ->and($settings->get(SettingKey::ReminderLimit))->toBe(['tank' => 3, 'fishroom' => null])
            ->and($settings->get(SettingKey::AssistantDailyLimit))->toBe(['tank' => 3, 'fishroom' => null])
            ->and($settings->get(SettingKey::Supplies))->toBe(['tank' => 5, 'fishroom' => null, 'low_stock_lead_days' => 14]);

        $this->getJson('/api/v1/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.plans.free.tank_limit', 1)
            ->assertJsonPath('data.plans.free.measurement_history_days', 30)
            ->assertJsonPath('data.plans.free.reminder_limit', 3)
            ->assertJsonPath('data.plans.free.supplies_limit', 5)
            ->assertJsonPath('data.plans.free.assistant_daily_limit', 3)
            ->assertJsonPath('data.plans.pro.tank_limit', null)
            ->assertJsonPath('data.plans.pro.measurement_history_days', null)
            ->assertJsonPath('data.plans.pro.reminder_limit', null)
            ->assertJsonPath('data.plans.pro.supplies_limit', null)
            ->assertJsonPath('data.plans.pro.assistant_daily_limit', null)
            ->assertJsonPath('data.plans.pro.trial_days', 14);

        $user = aquarist();
        $token = pro1MobileToken($user);

        $this->withToken($token)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.trial.can_start', true)
            ->assertJsonPath('data.trial.can_cancel', false)
            ->assertJsonPath('data.trial.active', false)
            ->assertJsonPath('data.trial.used', false)
            ->assertJsonPath('data.trial.trial_days', 14)
            ->assertJsonPath('data.limits.tank_limit', 1)
            ->assertJsonPath('data.limits.measurement_history_days', 30)
            ->assertJsonPath('data.limits.reminder_limit', 3)
            ->assertJsonPath('data.limits.supplies_limit', 5)
            ->assertJsonPath('data.limits.assistant_daily_limit', 3)
            ->assertJsonPath('data.limits.assistant_daily_used', 0)
            ->assertJsonPath('data.limits.assistant_daily_remaining', 3);
    });

    it('enforces custom admin setting values instead of hardcoded numbers', function () {
        Carbon::setTestNow('2026-12-10 10:00:00');
        shopSetting(SettingKey::MeasurementHistoryDays, ['tank' => 7, 'fishroom' => null]);
        shopSetting(SettingKey::ReminderLimit, ['tank' => 2, 'fishroom' => null]);
        shopSetting(SettingKey::AssistantDailyLimit, ['tank' => 1, 'fishroom' => null]);
        shopSetting(SettingKey::ProTrialDays, 21);

        $user = aquarist();
        $tank = tankFor($user);
        $token = pro1MobileToken($user);

        measure($user, $tank->id, ['ph' => '7.0'], now()->subDays(10));
        measure($user, $tank->id, ['ph' => '7.2'], now()->subDays(3));

        expect(app(ListMeasurements::class)->handle($user, $tank->id)->pluck('ph')->all())->toBe(['7.20']);
        $this->withToken($token)->getJson("/api/v1/tanks/{$tank->id}/measurements")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.history_days_limit', 7);

        app(CreateReminder::class)->handle($user, $tank->id, new ReminderData('water_change', null, '2026-12-12'));
        app(CreateReminder::class)->handle($user, $tank->id, new ReminderData('water_test', null, '2026-12-13'));
        $this->withToken($token)->postJson("/api/v1/tanks/{$tank->id}/reminders", [
            'type' => 'filter_cleaning',
            'due_on' => '2026-12-14',
        ])->assertForbidden()->assertJsonPath('error.code', 'reminder_limit');

        $this->withToken($token)->postJson('/api/v1/assistant/parse', ['text' => 'Policz CO2 dla KH 5 i pH 6,8'])->assertOk();
        $this->withToken($token)->postJson('/api/v1/assistant/parse', ['text' => 'Policz CO2 dla KH 5 i pH 6,8'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'assistant_daily_limit');

        $this->withToken($token)->postJson('/api/v1/pro/trial')->assertCreated();
        expect($user->refresh()->fishroom_ends_at?->toDateString())->toBe('2026-12-31');
    });
});

describe('every Free limit vs Pro unlimited on Web and API v1', function () {
    it('enforces tank limit (1 Free / unlimited Pro) on Web and API v1', function () {
        $free = aquarist();
        $freeToken = pro1MobileToken($free);
        tankFor($free, 'Jedyny');

        Livewire::actingAs($free)->test(TankForm::class)
            ->set('name', 'Drugi')->set('type', 'Roślinne')->set('size_band', 'small')
            ->call('save')
            ->assertHasErrors('form')
            ->assertSee('Plan Pro');

        $this->withToken($freeToken)->postJson('/api/v1/tanks', [
            'name' => 'Drugi API',
            'type' => 'Roślinne',
            'size_band' => 'small',
        ])->assertForbidden()->assertJsonPath('error.code', 'tank_limit');

        $pro = aquarist(fishroom: true);
        $proToken = pro1MobileToken($pro);
        tankFor($pro, 'Pro 1');
        $this->withToken($proToken)->postJson('/api/v1/tanks', [
            'name' => 'Pro 2',
            'type' => 'Roślinne',
            'size_band' => 'small',
        ])->assertCreated();
        expect(Tank::ownedBy($pro)->count())->toBe(2);
    });

    it('enforces measurement history (30 days Free / full Pro) on Web and API v1', function () {
        Carbon::setTestNow('2026-12-10 12:00:00');

        $free = aquarist();
        $freeTank = tankFor($free);
        $freeToken = pro1MobileToken($free);
        measure($free, $freeTank->id, ['ph' => '6.40'], now()->subDays(40));
        measure($free, $freeTank->id, ['ph' => '7.25'], now()->subDays(5));

        Livewire::actingAs($free)->test(MeasurementHistory::class, ['tankId' => $freeTank->id])
            ->assertOk()
            ->assertSee('7.25')
            ->assertDontSee('6.40')
            ->assertSee('ostatnie 30 dni');

        $this->withToken($freeToken)->getJson("/api/v1/tanks/{$freeTank->id}/measurements")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.values.ph', 7.25)
            ->assertJsonPath('meta.full_history', false)
            ->assertJsonPath('meta.history_days_limit', 30)
            ->assertJsonPath('meta.has_older_measurements', true);

        $pro = aquarist(fishroom: true);
        $proTank = tankFor($pro);
        $proToken = pro1MobileToken($pro);
        measure($pro, $proTank->id, ['ph' => '6.40'], now()->subDays(40));
        measure($pro, $proTank->id, ['ph' => '7.25'], now()->subDays(5));

        Livewire::actingAs($pro)->test(MeasurementHistory::class, ['tankId' => $proTank->id])
            ->assertOk()
            ->assertSee('7.25')
            ->assertSee('6.40');

        $this->withToken($proToken)->getJson("/api/v1/tanks/{$proTank->id}/measurements")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.full_history', true)
            ->assertJsonPath('meta.history_days_limit', null);
    });

    it('enforces reminders limit (3 Free / unlimited Pro) on Web and API v1', function () {
        Carbon::setTestNow('2026-12-10 10:00:00');

        $free = aquarist();
        $freeTank = tankFor($free);
        $freeToken = pro1MobileToken($free);

        foreach (['2026-12-12', '2026-12-13', '2026-12-14'] as $date) {
            app(CreateReminder::class)->handle($free, $freeTank->id, new ReminderData('water_change', null, $date));
        }

        Livewire::actingAs($free)->test(TankReminders::class, ['tankId' => $freeTank->id])
            ->assertSee('3 / 3')
            ->set('type', 'water_test')->set('due_on', '2026-12-15')
            ->call('save')
            ->assertHasErrors('form')
            ->assertSee('Plan Pro');

        $this->withToken($freeToken)->postJson("/api/v1/tanks/{$freeTank->id}/reminders", [
            'type' => 'water_test',
            'due_on' => '2026-12-15',
        ])->assertForbidden()->assertJsonPath('error.code', 'reminder_limit');

        $pro = aquarist(fishroom: true);
        $proTank = tankFor($pro);
        $proToken = pro1MobileToken($pro);
        foreach (['2026-12-12', '2026-12-13', '2026-12-14', '2026-12-15'] as $date) {
            $this->withToken($proToken)->postJson("/api/v1/tanks/{$proTank->id}/reminders", [
                'type' => 'water_change',
                'due_on' => $date,
            ])->assertCreated();
        }
        expect(Reminder::where('tank_id', $proTank->id)->count())->toBe(4);
    });

    it('enforces supplies limit (5 Free / unlimited Pro) on Web and API v1', function () {
        app(ImportPackage::class)->handle(kbPackage());
        $careIds = array_slice(array_map(fn ($e) => $e->id, app(Catalog::class)->snapshot(Area::Care)), 0, 6);

        $free = aquarist();
        $freeTank = tankFor($free);
        $freeToken = pro1MobileToken($free);

        for ($i = 0; $i < 5; $i++) {
            app(SaveSupply::class)->handle($free, $freeTank->id, new SupplyData($careIds[$i], 'ml', '100', '5'));
        }

        // 6. pozycja odrzucona w WWW i API v1
        $this->actingAs($free)->post(route('aquarium.supplies.store'), [
            'tank' => $freeTank->id,
            'catalog_id' => $careIds[5],
            'unit' => 'ml',
            'package_amount' => '100',
            'dose_amount' => '5',
        ])->assertSessionHasErrors('supply', null, 'supply');

        $this->withToken($freeToken)->postJson('/api/v1/supplies', [
            'tank_id' => $freeTank->id,
            'catalog_id' => $careIds[5],
            'unit' => 'ml',
            'package_amount' => 100,
        ])->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');

        // Pro ma brak limitu (null) i może dodać 6+ pozycji
        $pro = aquarist(fishroom: true);
        $proTank = tankFor($pro);
        $proToken = pro1MobileToken($pro);
        foreach ($careIds as $cid) {
            $this->withToken($proToken)->postJson('/api/v1/supplies', [
                'tank_id' => $proTank->id,
                'catalog_id' => $cid,
                'unit' => 'ml',
                'package_amount' => 100,
            ])->assertCreated();
        }
        expect($proTank->supplies()->active()->count())->toBe(6);

        $this->withToken($proToken)->getJson("/api/v1/supplies?tank_id={$proTank->id}")
            ->assertOk()
            ->assertJsonPath('meta.limit_per_tank', null);
    });

    it('enforces Assistant daily limit (3/day Free with daily reset / unlimited Pro) on Web and API v1 without storing query text', function () {
        Carbon::setTestNow('2026-12-10 10:00:00');
        app(ImportPackage::class)->handle(kbPackage());

        $free = aquarist();
        $freeToken = pro1MobileToken($free);

        // 2 pytania przez WWW + 1 przez API v1 = wspólny licznik domenowy (3/3)
        $this->actingAs($free)->post(route('advisor.assistant.parse'), [
            'text' => 'Policz CO2 dla KH 5 i pH 6,8',
        ])->assertOk()->assertSee('1 / 3');

        $this->actingAs($free)->post(route('advisor.assistant.parse'), [
            'text' => 'Policz CO2 dla KH 4 i pH 7,0',
        ])->assertOk()->assertSee('2 / 3');

        $this->withToken($freeToken)->postJson('/api/v1/assistant/parse', [
            'text' => 'Zmierzyłem azotany, wyszło NO3 25',
        ])->assertOk()
            ->assertJsonPath('meta.daily_used', 3)
            ->assertJsonPath('meta.daily_limit', 3)
            ->assertJsonPath('meta.daily_remaining', 0);

        // 4. pytanie odrzucone zarówno przez API v1, jak i przez WWW
        $this->withToken($freeToken)->postJson('/api/v1/assistant/parse', [
            'text' => 'Sekretne pytanie czwarte',
        ])->assertForbidden()->assertJsonPath('error.code', 'assistant_daily_limit');

        $this->actingAs($free)->post(route('advisor.assistant.parse'), [
            'text' => 'Sekretne pytanie czwarte',
        ])->assertForbidden();

        // Treść zapytań nie istnieje w tabeli licznika
        $row = AssistantDailyUsage::where('user_id', $free->id)->sole();
        expect($row->count)->toBe(3)
            ->and(array_keys($row->getAttributes()))->not->toContain('text', 'query', 'prompt');

        // Następnego dnia licznik resetuje się do 0
        Carbon::setTestNow('2026-12-11 08:00:00');
        $this->withToken($freeToken)->postJson('/api/v1/assistant/parse', [
            'text' => 'Policz CO2 dla KH 5 i pH 6,8',
        ])->assertOk()->assertJsonPath('meta.daily_used', 1);

        // Pro nie ma dziennego limitu
        $pro = aquarist(fishroom: true);
        $proToken = pro1MobileToken($pro);
        for ($i = 0; $i < 5; $i++) {
            $this->withToken($proToken)->postJson('/api/v1/assistant/parse', [
                'text' => 'Policz CO2 dla KH 5 i pH 6,8',
            ])->assertOk()->assertJsonPath('meta.daily_limit', null);
        }
    });
});

describe('one-time cardless Pro trial and cancellation', function () {
    it('starts once on Web, audits in activitylog, cancels in one click and blocks a second trial', function () {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $user = aquarist();

        // Przycisk startu widoczny na /moje-konto oraz /moje-akwarium
        $this->actingAs($user)->get(route('account'))->assertOk()->assertSee('Rozpocznij 14-dniowy okres próbny Pro');
        $this->actingAs($user)->get(route('aquarium.index'))->assertOk()->assertSee('Rozpocznij 14-dniowy okres próbny Pro');

        $this->actingAs($user)->post(route('account.pro-trial.start'))
            ->assertRedirect();

        $user->refresh();
        expect($user->tier())->toBe(Tier::Fishroom)
            ->and($user->isOnProTrial())->toBeTrue()
            ->and($user->hasUsedProTrial())->toBeTrue()
            ->and($user->fishroom_ends_at?->toDateString())->toBe('2026-12-24')
            ->and($user->pro_trial_ends_at?->toDateString())->toBe('2026-12-24');

        expect(AccessChange::where('user_id', $user->id)->where('kind', AccessChangeKind::FishroomTrialStarted->value)->count())->toBe(1);
        expect(Activity::where('log_name', 'access')->where('event', 'pro_trial_started')->where('subject_id', $user->id)->count())->toBe(1);

        // Próba ponownego startu w trakcie okresu próbnego -> 403
        $this->actingAs($user)->post(route('account.pro-trial.start'))->assertForbidden();

        // Rezygnacja jednym przyciskiem kończy okres natychmiast
        $this->actingAs($user)->get(route('account'))->assertOk()->assertSee('Zrezygnuj z okresu próbnego Pro');
        $this->actingAs($user)->post(route('account.pro-trial.cancel'))->assertRedirect();

        $user->refresh();
        expect($user->tier())->toBe(Tier::Tank)
            ->and($user->fishroom_ends_at)->toBeNull()
            ->and($user->pro_trial_cancelled_at)->not->toBeNull()
            ->and($user->isOnProTrial())->toBeFalse()
            ->and($user->hasUsedProTrial())->toBeTrue();

        expect(AccessChange::where('user_id', $user->id)->where('kind', AccessChangeKind::FishroomTrialCancelled->value)->count())->toBe(1);
        expect(Activity::where('log_name', 'access')->where('event', 'pro_trial_cancelled')->where('subject_id', $user->id)->count())->toBe(1);

        // Ponowny start po rezygnacji zablokowany (raz na konto) zarówno w WWW, jak i w API v1
        $this->actingAs($user)->post(route('account.pro-trial.start'))->assertForbidden();
        $token = pro1MobileToken($user);
        $this->withToken($token)->postJson('/api/v1/pro/trial')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'pro_trial_already_used');
    });

    it('starts and cancels Pro trial via API v1 and denies already-Pro, admin and suspended accounts', function () {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $user = aquarist();
        $token = pro1MobileToken($user);

        $this->withToken($token)->postJson('/api/v1/pro/trial')
            ->assertCreated()
            ->assertJsonPath('data.user.tier', 'fishroom')
            ->assertJsonPath('data.user.plan', 'Pro')
            ->assertJsonPath('data.trial.active', true)
            ->assertJsonPath('data.trial.used', true)
            ->assertJsonPath('data.trial.can_start', false)
            ->assertJsonPath('data.trial.can_cancel', true);

        $this->withToken($token)->deleteJson('/api/v1/pro/trial')
            ->assertOk()
            ->assertJsonPath('data.user.tier', 'tank')
            ->assertJsonPath('data.user.plan', 'Free')
            ->assertJsonPath('data.trial.active', false)
            ->assertJsonPath('data.trial.can_cancel', false);

        // Ponowna rezygnacja gdy brak aktywnego trialu -> 403
        $this->withToken($token)->deleteJson('/api/v1/pro/trial')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'pro_trial_not_active');

        // Konto już na Pro (płatnym), admin i zawieszone nie mogą uruchomić trialu
        $paidPro = aquarist(fishroom: true);
        $this->actingAs($paidPro)->post(route('account.pro-trial.start'))->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('account.pro-trial.start'))->assertForbidden();

        $suspended = User::factory()->create(['suspended_at' => now()]);
        $this->actingAs($suspended)->post(route('account.pro-trial.start'))->assertForbidden();
    });
});

describe('read-only preservation of over-limit data after Pro trial ends', function () {
    it('keeps all data intact and makes over-limit tanks, reminders, supplies, measurements and plans read-only on Web and API v1', function () {
        Carbon::setTestNow('2026-12-01 10:00:00');
        app(ImportPackage::class)->handle(kbPackage());
        $careIds = array_slice(array_map(fn ($e) => $e->id, app(Catalog::class)->snapshot(Area::Care)), 0, 6);
        $equipmentId = app(Catalog::class)->snapshot(Area::Equipment)[0]->id;

        $user = aquarist();
        $token = pro1MobileToken($user);

        // Uruchamiamy okres próbny Pro (14 dni) i tworzymy dane ponad limity Free
        $this->withToken($token)->postJson('/api/v1/pro/trial')->assertCreated();
        $user->refresh();

        $tank1 = tankFor($user, 'Pierwszy');
        $tank2 = tankFor($user, 'Drugi ponad limit');

        // Stary pomiar (>30 dni od momentu po końcu okresu próbnego) i świeży pomiar
        measure($user, $tank1->id, ['ph' => '6.60'], Carbon::parse('2026-10-15 10:00:00', 'UTC'));
        measure($user, $tank1->id, ['ph' => '7.20'], Carbon::parse('2026-12-10 10:00:00', 'UTC'));

        // 4 przypomnienia w zbiorniku #1 (limit Free = 3)
        $reminders = [];
        foreach (['2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23'] as $due) {
            $reminders[] = app(CreateReminder::class)->handle($user, $tank1->id, new ReminderData('water_change', null, $due));
        }

        // 6 zapasów w zbiorniku #1 (limit Free = 5)
        $supplies = [];
        for ($i = 0; $i < 6; $i++) {
            $supplies[] = app(SaveSupply::class)->handle($user, $tank1->id, new SupplyData($careIds[$i], 'ml', '100', '5'));
        }

        // 2 szkice planów (limit Free = 1)
        $plan1 = app(CreatePlan::class)->handle($user, new PlanData('Plan 1', 'Roślinne', 'small', null, ''));
        $plan2 = app(CreatePlan::class)->handle($user, new PlanData('Plan 2', 'Roślinne', 'medium', null, ''));

        // Koniec okresu próbnego (naturalne wygaśnięcie po 14 dniach)
        Carbon::setTestNow('2026-12-16 10:00:00');
        expect($user->refresh()->tier())->toBe(Tier::Tank);

        // 1. Żadne dane nie zostały usunięte, wszystko jest nadal w bazie i w eksporcie konta
        expect(Tank::ownedBy($user)->count())->toBe(2)
            ->and(Measurement::where('tank_id', $tank1->id)->count())->toBe(2)
            ->and(Reminder::where('tank_id', $tank1->id)->count())->toBe(4)
            ->and(TankSupply::where('tank_id', $tank1->id)->active()->count())->toBe(6)
            ->and(TankPlan::ownedBy($user)->count())->toBe(2);

        $export = app(ExportAccount::class)->handle($user);
        expect($export['tanks'])->toHaveCount(2)
            ->and($export['tanks'][0]['measurements'])->toHaveCount(2);

        // 2. Zbiornik #1 jest edytowalny; Zbiornik #2 jest tylko do odczytu (Web + API v1)
        $this->withToken($token)->getJson('/api/v1/tanks')
            ->assertOk()
            ->assertJsonPath('data.0.read_only', false)
            ->assertJsonPath('data.1.read_only', true);

        Livewire::actingAs($user)->test(TankIndex::class)
            ->assertSee('Pierwszy')
            ->assertSee('Drugi ponad limit')
            ->assertSee('Tylko do odczytu');

        app(UpdateTank::class)->handle($user, $tank1->id, new TankData('Pierwszy edytowany', 'Ogólne / Towarzyskie', 'medium'));
        expect(fn () => app(UpdateTank::class)->handle($user, $tank2->id, new TankData('Zmieniony', 'Ogólne / Towarzyskie', 'medium')))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        expect(fn () => app(SaveMeasurement::class)->handle($user, $tank2->id, new MeasurementData(now(), ['ph' => '7.0'])))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        expect(fn () => app(AddToLivestock::class)->handle($user, $tank2->id, new LivestockData(Area::Fauna, 'FN0011', 5), acknowledge: true))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        expect(fn () => app(SaveEquipment::class)->handle($user, $tank2->id, new EquipmentData($equipmentId, 1)))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');

        $this->withToken($token)->patchJson("/api/v1/tanks/{$tank2->id}", ['name' => 'Zmieniony API'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tank_read_only');
        $this->withToken($token)->postJson("/api/v1/tanks/{$tank2->id}/measurements", ['values' => ['ph' => '7.0']])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tank_read_only');
        $this->withToken($token)->postJson("/api/v1/tanks/{$tank2->id}/reminders", ['type' => 'water_change', 'due_on' => '2026-12-25'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tank_read_only');
        $this->withToken($token)->postJson('/api/v1/supplies', ['tank_id' => $tank2->id, 'catalog_id' => $careIds[0], 'unit' => 'ml', 'package_amount' => 100])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tank_read_only');

        // 3. Pomiar starszy niż 30 dni ukryty w historii Free, ale zachowany w bazie
        $this->withToken($token)->getJson("/api/v1/tanks/{$tank1->id}/measurements")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.has_older_measurements', true);

        // 4. Przypomnienia #1-3 edytowalne, #4 tylko do odczytu (można anulować)
        $r4 = $reminders[3];
        $r4Occ = $r4->occurrences()->sole();
        expect(fn () => app(UpdateReminder::class)->handle($user, $r4->id, new ReminderData('other', 'Nowe', '2026-12-25', null, $r4->version)))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        expect(fn () => app(CompleteReminder::class)->handle($user, $r4Occ->id))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        $this->withToken($token)->patchJson("/api/v1/reminders/{$r4->id}", ['label' => 'Zmiana'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'reminder_read_only');
        $this->withToken($token)->postJson("/api/v1/reminders/occurrences/{$r4Occ->id}/complete")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'reminder_read_only');
        // Anulowanie nadmiarowego przypomnienia jest dozwolone
        $this->withToken($token)->deleteJson("/api/v1/reminders/{$r4->id}")
            ->assertOk()
            ->assertJsonPath('data.cancelled', true);

        // 5. Zapasy #1-5 edytowalne, #6 tylko do odczytu (można zarchiwizować)
        $s6 = $supplies[5];
        Livewire::actingAs($user)->test(TankSupplies::class, ['tankId' => $tank1->id])
            ->assertSee('Tylko do odczytu');

        expect(fn () => app(UpdateSupply::class)->handle($user, $s6->id, new UpdateSupplyData(hasRemainingAmount: true, remainingAmount: '50')))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        expect(fn () => app(RecordSupplyEvent::class)->handle($user, $s6->id, new SupplyEventData(SupplyEventKind::Use, 'ro-use-1')))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        $this->withToken($token)->patchJson("/api/v1/supplies/{$s6->id}", ['remaining_amount' => 50])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'supply_read_only');
        $this->withToken($token)->postJson("/api/v1/supplies/{$s6->id}/events", ['kind' => 'use', 'idempotency_key' => 'ro-api-1'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'supply_read_only');
        // Archiwizacja nadmiarowego zapasu jest dozwolona
        app(ArchiveSupply::class)->handle($user, $s6->id);
        expect($s6->fresh()->archived_at)->not->toBeNull();

        // 6. Szkic planu #1 edytowalny, #2 tylko do odczytu (można usunąć)
        app(ChangePlanItem::class)->handle($user, $plan1->id, Area::Fauna, 'FN0011', 5);
        expect(fn () => app(ChangePlanItem::class)->handle($user, $plan2->id, Area::Fauna, 'FN0011', 5))
            ->toThrow(AuthorizationException::class, 'tylko do odczytu');
        app(DeletePlan::class)->handle($user, $plan2->id);
        expect(TankPlan::find($plan2->id))->toBeNull();

        // 7. Usunięcie nadmiarowego zbiornika #2 pozostaje dozwolone
        app(DeleteTank::class)->handle($user, $tank2->id);
        expect(Tank::find($tank2->id))->toBeNull()
            ->and(Tank::find($tank1->id))->not->toBeNull();
    });

    it('also applies read-only immediately after one-button trial cancellation without deleting data', function () {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $user = aquarist();
        $token = pro1MobileToken($user);

        $this->withToken($token)->postJson('/api/v1/pro/trial')->assertCreated();
        $user->refresh();
        $tank1 = tankFor($user, 'Zostaje edytowalny');
        $tank2 = tankFor($user, 'Po rezygnacji tylko do odczytu');
        app(CreateReminder::class)->handle($user, $tank1->id, new ReminderData('water_change', null, '2026-12-12'));
        app(CreateReminder::class)->handle($user, $tank1->id, new ReminderData('water_change', null, '2026-12-13'));
        app(CreateReminder::class)->handle($user, $tank1->id, new ReminderData('water_change', null, '2026-12-14'));
        $r4 = app(CreateReminder::class)->handle($user, $tank1->id, new ReminderData('water_change', null, '2026-12-15'));

        // Rezygnacja jednym kliknięciem
        $this->actingAs($user)->post(route('account.pro-trial.cancel'))->assertRedirect();
        $user->refresh();

        expect(Tank::ownedBy($user)->count())->toBe(2)
            ->and(Reminder::where('tank_id', $tank1->id)->count())->toBe(4);

        $this->withToken($token)->patchJson("/api/v1/tanks/{$tank2->id}", ['name' => 'Blokada'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tank_read_only');

        $this->withToken($token)->patchJson("/api/v1/reminders/{$r4->id}", ['label' => 'Blokada'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'reminder_read_only');

        // Anulowanie nadmiarowego przypomnienia pozostaje możliwe
        app(CancelReminder::class)->handle($user, $r4->id);
        expect($r4->fresh()->state)->toBe(Reminder::CANCELLED);

        expect(DB::table('activity_log')->where('log_name', 'access')->where('subject_id', $user->id)->count())->toBe(2);
    });
});
