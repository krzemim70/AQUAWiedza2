<?php

use App\Domain\Admin\Actions\BuildOperatorSummary;
use App\Domain\Admin\Models\FailedJob;
use App\Domain\IdentityAccess\Actions\ApproveShopApplication;
use App\Domain\IdentityAccess\Actions\RejectShopApplication;
use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\KnowledgeBase\Actions\ActivateBatch;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\SavePhoto;
use App\Domain\KnowledgeBase\Actions\SaveRecordSpec;
use App\Domain\KnowledgeBase\Actions\UpdateDescription;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\AdvanceOrder;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\GrantActivationException;
use App\Domain\Shops\Actions\ResumeShop;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Review;
use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Resources\ActivityLogs\Pages\ViewActivityLog;
use App\Filament\Widgets\AdminEcosystemChart;
use App\Filament\Widgets\AdminOrdersChart;
use App\Filament\Widgets\AdminOverviewWidget;
use App\Filament\Widgets\FailedJobsWidget;
use App\Filament\Widgets\LatestOrdersWidget;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

function adminWithTwoFactor(): array
{
    $secret = 'JBSWY3DPEHPK3PXP';
    $admin = User::factory()->admin()->create();
    $admin->saveAppAuthenticationSecret($secret);

    return [$admin, [AdminLogin::VERIFIED_SECRET => hash('sha256', $secret)]];
}

it('builds operator summary from module contracts and renders /admin widgets without leaking contact or payload data', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 20]);

    [$admin, $adminSession] = adminWithTwoFactor();
    $fishroomUser = User::factory()->create(['fishroom_ends_at' => now()->addDays(10)]);
    $regularUser = User::factory()->create([
        'name' => 'TajnyNickKlienta',
        'email' => 'tajny.klient@example.test',
    ]);

    // 2 oczekujące zgłoszenia + 1 zatwierdzone
    ShopApplication::create([
        'user_id' => $regularUser->id,
        'company_name' => 'Sklep Oczekujący 1',
        'nip' => '5260250274',
        'address' => 'ul. Wodna 1, Poznań',
        'phone' => '500100200',
    ]);
    ShopApplication::create([
        'user_id' => $fishroomUser->id,
        'company_name' => 'Sklep Oczekujący 2',
        'nip' => '7740001454',
        'address' => 'ul. Wodna 2, Gdańsk',
        'phone' => '500100201',
    ]);

    // 3 niezatwierdzone zdjęcia + 1 zatwierdzone (zostawiamy 3 niezatwierdzone w bazie)
    Photo::query()->update(['verified' => true, 'verified_at' => now()]);
    Photo::query()->limit(3)->update(['verified' => false, 'verified_at' => null]);

    // 1 partia pending
    $pendingBatch = Batch::create([
        'state' => Batch::PENDING,
        'checksum' => null,
        'files' => [],
        'counts' => ['fauna' => 0, 'flora' => 0, 'equipment' => 0, 'care' => 0],
        'errors' => [],
    ]);

    // 1 specyfikacja draft + 1 wyłączona
    $care = Record::query()->where('area', Area::Care->value)->where('legacy_id', 'CH0089')->firstOrFail();
    $fauna = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0001')->firstOrFail();
    app(SaveRecordSpec::class)->handle($admin, new SaveRecordSpecData(
        recordId: $care->id,
        sourceKind: SpecSourceKind::CatalogQuote,
        sourceRef: null,
        evidenceQuote: 'pozwala bezpiecznie obniżać pH',
        ean: null,
        attributes: ['parameter' => 'ph', 'direction' => 'down'],
    ));
    $disabledSpec = app(SaveRecordSpec::class)->handle($admin, new SaveRecordSpecData(
        recordId: $fauna->id,
        sourceKind: SpecSourceKind::CatalogQuote,
        sourceRef: null,
        evidenceQuote: 'pH 7,0–8,5',
        ean: null,
        attributes: ['ph' => ['min' => 7.0, 'max' => 8.5]],
    ));
    $disabledSpec->update([
        'status' => RecordSpecStatus::Disabled,
        'disabled_reason' => 'Zmiana opisu po imporcie.',
        'disabled_at' => now(),
    ]);

    // Sklep aktywny, oferty, 2 zamówienia (1 nowe, 1 odebrane) oraz opinie
    [$shop, $owner, $location] = openShop('1234563218', 'Rafa Morska');
    $offer = publishedOffer($owner, $shop, $location, faunaIds(1)[0], 10);

    app(ChangeCart::class)->handle($regularUser, $offer->id, 2);
    $newOrders = app(SubmitCart::class)->handle($regularUser, 'klucz-zamowienia-01', '609 111 222');
    $newOrder = $newOrders[0];

    app(ChangeCart::class)->handle($fishroomUser, $offer->id, 1);
    $pickedOrders = app(SubmitCart::class)->handle($fishroomUser, 'klucz-zamowienia-02', '609 333 444');
    $pickedOrder = app(ApproveOrder::class)->handle($owner, $pickedOrders[0]);
    app(AdvanceOrder::class)->handle($owner, $pickedOrder, OrderState::Paid);
    app(AdvanceOrder::class)->handle($owner, $pickedOrder, OrderState::Preparing);
    app(AdvanceOrder::class)->handle($owner, $pickedOrder, OrderState::Ready);
    app(AdvanceOrder::class)->handle($owner, $pickedOrder, OrderState::PickedUp);
    $pickedOrder->refresh();

    Review::create(['shop_id' => $shop->id, 'order_id' => $pickedOrder->id, 'customer_id' => $fishroomUser->id, 'rating' => 5, 'comment' => 'Świetny sklep']);
    Review::create(['shop_id' => $shop->id, 'order_id' => $newOrder->id, 'customer_id' => $regularUser->id, 'rating' => 2, 'comment' => 'Ukryta', 'hidden_reason' => 'Spam']);

    // 2 zadania w jobs i 1 w failed_jobs
    DB::table('jobs')->insert([
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp],
        ['queue' => 'imports', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp],
    ]);
    $failedUuid = (string) Str::uuid();
    DB::table('failed_jobs')->insert([
        'uuid' => $failedUuid,
        'connection' => 'database',
        'queue' => 'imports',
        'payload' => json_encode(['secretPayload' => 'TajnyPayloadSerializacji'], JSON_THROW_ON_ERROR),
        'exception' => "RuntimeException: Błąd przetwarzania importu\n#0 /app/Job.php(12): run()",
        'failed_at' => now(),
    ]);

    // Kontrakt i akcja domenowa
    expect(fn () => app(BuildOperatorSummary::class)->handle($regularUser, 30))
        ->toThrow(AuthorizationException::class);

    $summary = app(BuildOperatorSummary::class)->handle($admin, 30);
    expect($summary->pendingShopApplications)->toBe(2)
        ->and($summary->activeShops)->toBe(1)
        ->and($summary->newOrdersCount)->toBe(1)
        ->and($summary->periodOrdersCount)->toBe(2)
        ->and($summary->periodOrdersTotalGrosze)->toBe(4500)
        ->and($summary->unverifiedPhotos)->toBe(3)
        ->and($summary->draftSpecs)->toBe(1)
        ->and($summary->disabledSpecs)->toBe(1)
        ->and($summary->pendingEditorialItems())->toBe(5)
        ->and($summary->pendingBatches)->toBe(1)
        ->and($summary->activeBatchId)->not->toBe($pendingBatch->id)
        ->and($summary->activeAccounts)->toBe(4)
        ->and($summary->tankAccounts)->toBe(3)
        ->and($summary->fishroomAccounts)->toBe(1)
        ->and($summary->visibleReviews)->toBe(1)
        ->and($summary->hiddenReviews)->toBe(1)
        ->and($summary->pendingJobs)->toBe(2)
        ->and($summary->failedJobs)->toBe(1)
        ->and($summary->dailyOrdersCreated)->toHaveCount(30)
        ->and($summary->dailyOrdersPickedUp)->toHaveCount(30)
        ->and($summary->dailyRegistrations)->toHaveCount(30)
        ->and($summary->dailyOffersPublished)->toHaveCount(30)
        ->and($summary->latestOrders)->toHaveCount(2);

    // Brak uprawnień dla zwykłego użytkownika
    $this->actingAs($regularUser)->get('/admin')->assertForbidden();

    // Widok HTTP /admin dla administratora
    $response = $this->actingAs($admin, 'admin')
        ->withSession($adminSession)
        ->get('/admin')
        ->assertOk();

    $response->assertSee('7 dni')
        ->assertSee('30 dni')
        ->assertSee('90 dni')
        ->assertSee('Zgłoszenia sklepów')
        ->assertSee('Zamówienia sklepów (30 dni)')
        ->assertSee('2 (45,00 zł)')
        ->assertSee('Baza wiedzy i redakcja')
        ->assertSee('Kolejka i błędy w tle')
        ->assertSee('Rafa Morska')
        ->assertSee((string) $pickedOrder->ean13)
        ->assertSee("/admin/zamowienia/{$pickedOrder->id}")
        ->assertSee('Błąd przetwarzania importu')
        ->assertDontSee('TajnyNickKlienta')
        ->assertDontSee('tajny.klient@example.test')
        ->assertDontSee('609 111 222')
        ->assertDontSee('TajnyPayloadSerializacji')
        ->assertDontSee('filamentphp.com')
        ->assertDontSeeHtml('filament-info-widget');

    expect(Filament::getPanel('admin')->getWidgets())->not->toContain(FilamentInfoWidget::class);

    // Testy Livewire widżetów i filtra okresu
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');

    Livewire::test(Dashboard::class)
        ->set('filters.days', '7')
        ->assertSee('7 dni')
        ->assertDontSee('filamentphp.com')
        ->assertDontSeeHtml('filament-info-widget');

    Livewire::test(AdminOverviewWidget::class, ['pageFilters' => ['days' => '7']])
        ->assertSee('Zamówienia sklepów (7 dni)')
        ->assertSee('2 (45,00 zł)')
        ->assertSeeHtml('statsOverviewStatChart');

    Livewire::test(AdminOrdersChart::class, ['pageFilters' => ['days' => '7']])
        ->assertSee('Zamówienia: złożone i odebrane');

    Livewire::test(AdminEcosystemChart::class, ['pageFilters' => ['days' => '7']])
        ->assertSee('Nowe konta i opublikowane oferty');

    Livewire::test(LatestOrdersWidget::class)
        ->assertSee((string) $pickedOrder->ean13)
        ->assertSee('Rafa Morska')
        ->assertDontSee('TajnyNickKlienta')
        ->assertDontSee('609 111 222');

    $failedJobs = Livewire::test(FailedJobsWidget::class)
        ->assertSee('Błąd przetwarzania importu')
        ->assertDontSee('TajnyPayloadSerializacji')
        ->mountTableAction('details', FailedJob::query()->firstOrFail());

    expect($failedJobs->effects['partials']['action-modals'])
        ->toContain($failedUuid, 'RuntimeException: Błąd przetwarzania importu')
        ->not->toContain('TajnyPayloadSerializacji');

    $failedModel = FailedJob::query()->firstOrFail();
    expect(fn () => $failedModel->save())->toThrow(LogicException::class)
        ->and(fn () => $failedModel->delete())->toThrow(LogicException::class);
});

it('writes Polish activity_log entries when approving or rejecting shop applications and running operator actions', function () {
    $import = app(ImportPackage::class)->handle(kbPackage());
    $admin = User::factory()->admin()->create();
    $applicant1 = User::factory()->shop()->create(['email' => 'wniosek1@example.test']);
    $applicant2 = User::factory()->shop()->create(['email' => 'wniosek2@example.test']);

    $app1 = ShopApplication::create([
        'user_id' => $applicant1->id,
        'company_name' => 'Akwarystyka Alfa',
        'nip' => '5260250274',
        'address' => 'ul. Rybna 1, Poznań',
        'phone' => '501000111',
    ]);
    $app2 = ShopApplication::create([
        'user_id' => $applicant2->id,
        'company_name' => 'Akwarystyka Beta',
        'nip' => '7740001454',
        'address' => 'ul. Rybna 2, Gdańsk',
        'phone' => '502000222',
    ]);

    app(ApproveShopApplication::class)->handle($admin, $app1, 'Dokumenty poprawne');
    app(RejectShopApplication::class)->handle($admin, $app2, 'Nieczytelny skan');

    $approvedLog = Activity::query()->where('log_name', 'shop_applications')->where('event', 'approved')->sole();
    expect($approvedLog->description)->toBe('Zatwierdzono zgłoszenie sklepu.')
        ->and($approvedLog->causer_id)->toBe($admin->id)
        ->and($approvedLog->subject_type)->toBe(ShopApplication::class)
        ->and($approvedLog->subject_id)->toBe($app1->id)
        ->and($approvedLog->getProperty('nip'))->toBe('5260250274')
        ->and($approvedLog->getProperty('reason'))->toBe('Dokumenty poprawne')
        ->and($approvedLog->getProperty('email'))->toBeNull()
        ->and($approvedLog->getProperty('phone'))->toBeNull();

    $rejectedLog = Activity::query()->where('log_name', 'shop_applications')->where('event', 'rejected')->sole();
    expect($rejectedLog->description)->toBe('Odrzucono zgłoszenie sklepu.')
        ->and($rejectedLog->causer_id)->toBe($admin->id)
        ->and($rejectedLog->subject_type)->toBe(ShopApplication::class)
        ->and($rejectedLog->subject_id)->toBe($app2->id)
        ->and($rejectedLog->getProperty('nip'))->toBe('7740001454')
        ->and($rejectedLog->getProperty('reason'))->toBe('Nieczytelny skan');

    // Sprawdzenie polskich opisów dla 7 ujednoliconych akcji domenowych
    app(ChangeSetting::class)->handle(new ChangeSettingData($admin, SettingKey::FishroomPrice, 2100, 'Zmiana ceny'));

    $record = Record::query()->where('area', Area::Fauna->value)->where('legacy_id', 'FN0001')->firstOrFail();
    $photo = Photo::query()->where('record_id', $record->id)->firstOrFail();
    app(SavePhoto::class)->handle($admin, $record, [
        'url' => $photo->url,
        'author' => 'Autor Testowy',
        'licence' => 'CC-BY',
        'verified' => true,
    ], $photo);
    app(UpdateDescription::class)->handle($admin, $record, 'Nowy opis testowy gatunku.', 'Redakcja');

    [$shop] = openShop('1234563218', 'Sklep Do Moderacji');
    app(GrantActivationException::class)->handle($admin, $shop, now()->subHour(), now()->addDays(7), 'Pilotaż');
    app(SuspendShop::class)->handle($admin, $shop, 'Kontrola jakości');
    app(ResumeShop::class)->handle($admin, $shop, 'Zakończono kontrolę');

    $dir = kbPackage();
    $second = app(ImportPackage::class)->handle($dir, $admin);
    expect($second->batch->id)->toBe($import->batch->id);
    $newBatch = Batch::create([
        'state' => Batch::PENDING,
        'checksum' => null,
        'files' => [],
        'counts' => ['fauna' => 0, 'flora' => 0, 'equipment' => 0, 'care' => 0],
        'errors' => [],
    ]);
    app(ActivateBatch::class)->handle($newBatch, $admin);

    $descriptions = Activity::query()->pluck('description')->all();
    expect($descriptions)->toContain('Zmieniono ustawienie systemowe.')
        ->toContain('Zapisano metadane zdjęcia katalogu.')
        ->toContain('Zaktualizowano opis rekordu katalogu.')
        ->toContain('Przyznano odstępstwo od progu aktywacji sklepu.')
        ->toContain('Wstrzymano sklep.')
        ->toContain('Wznowiono działalność sklepu.')
        ->toContain('Aktywowano partię katalogu.');
});

it('serves read-only /admin/audyt and /admin/audyt/{id} to admin, enforces 403 for regular users, and supports tabs and filters', function () {
    [$admin, $adminSession] = adminWithTwoFactor();
    $regularUser = User::factory()->create();

    $appLog = Activity::create([
        'log_name' => 'shop_applications',
        'description' => 'Zatwierdzono zgłoszenie sklepu.',
        'subject_type' => ShopApplication::class,
        'subject_id' => 11,
        'causer_type' => User::class,
        'causer_id' => $admin->id,
        'event' => 'approved',
        'properties' => [
            'nip' => '5260250274',
            'reason' => 'Weryfikacja OK',
            'secret_token' => 'NIE_POKAZYWAC',
        ],
        'created_at' => now()->subDay(),
    ]);

    $systemLog = Activity::create([
        'log_name' => 'default',
        'description' => 'setting changed',
        'subject_type' => null,
        'subject_id' => null,
        'causer_type' => null,
        'causer_id' => null,
        'event' => null,
        'properties' => ['key' => 'fishroom.price_grosze'],
        'created_at' => now(),
    ]);

    // Uprawnienia tylko do odczytu
    expect(ActivityLogResource::canCreate())->toBeFalse()
        ->and(ActivityLogResource::canEdit($appLog))->toBeFalse()
        ->and(ActivityLogResource::canDelete($appLog))->toBeFalse()
        ->and(ActivityLogResource::canDeleteAny())->toBeFalse();

    // Zwykły użytkownik otrzymuje 403
    $this->actingAs($regularUser)->get('/admin/audyt')->assertForbidden();
    $this->actingAs($regularUser)->get("/admin/audyt/{$appLog->id}")->assertForbidden();

    // Admin otrzymuje 200 na liście i szczegółach
    $this->actingAs($admin, 'admin')
        ->withSession($adminSession)
        ->get('/admin/audyt')
        ->assertOk()
        ->assertSee('Dziennik audytu')
        ->assertSee('Zatwierdzono zgłoszenie sklepu.')
        ->assertSee('Zmieniono ustawienie systemowe.');

    $this->actingAs($admin, 'admin')
        ->withSession($adminSession)
        ->get("/admin/audyt/{$appLog->id}")
        ->assertOk()
        ->assertSee('Zatwierdzono zgłoszenie sklepu.')
        ->assertSee('5260250274')
        ->assertSee('Weryfikacja OK')
        ->assertDontSee('NIE_POKAZYWAC');

    // Zakładki, filtry i odmowa dostępu w Livewire
    Filament::setCurrentPanel('admin');

    $this->actingAs($regularUser, 'admin');
    Livewire::test(ListActivityLogs::class)->assertForbidden();
    Livewire::test(ViewActivityLog::class, ['record' => $appLog->getKey()])->assertForbidden();

    $this->actingAs($admin, 'admin');
    Livewire::test(ListActivityLogs::class)
        ->assertCanSeeTableRecords([$appLog, $systemLog])
        ->set('activeTab', 'shop_applications')
        ->assertCanSeeTableRecords([$appLog])
        ->assertCanNotSeeTableRecords([$systemLog])
        ->set('activeTab', 'all')
        ->filterTable('log_name', 'default')
        ->assertCanSeeTableRecords([$systemLog])
        ->assertCanNotSeeTableRecords([$appLog])
        ->resetTableFilters()
        ->filterTable('operator_only', true)
        ->assertCanSeeTableRecords([$appLog])
        ->assertCanNotSeeTableRecords([$systemLog])
        ->resetTableFilters()
        ->filterTable('created_at', [
            'from' => now()->timezone((string) config('app.display_timezone'))->toDateString(),
            'until' => now()->timezone((string) config('app.display_timezone'))->toDateString(),
        ])
        ->assertCanSeeTableRecords([$systemLog])
        ->assertCanNotSeeTableRecords([$appLog]);

    Livewire::test(ViewActivityLog::class, ['record' => $appLog->getKey()])
        ->assertOk()
        ->assertSee('Zatwierdzono zgłoszenie sklepu.')
        ->assertSee('5260250274')
        ->assertDontSee('NIE_POKAZYWAC');
});
