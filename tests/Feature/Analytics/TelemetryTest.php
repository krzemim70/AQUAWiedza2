<?php

use App\Domain\Analytics\Actions\BuildFunnelReport;
use App\Domain\Analytics\Actions\PurgeAnalyticsEvents;
use App\Domain\Analytics\Actions\RecordEvent;
use App\Domain\Analytics\Data\RecordEventData;
use App\Domain\Analytics\Models\AnalyticsChannel;
use App\Domain\Analytics\Models\AnalyticsEvent;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\IdentityAccess\Actions\ActivateAccount;
use App\Domain\IdentityAccess\Actions\DeleteAccount;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Actions\RegisterAccount;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\IdentityAccess\Data\RegisterAccountData;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\Models\ShopState;
use App\Filament\Pages\FunnelPage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function statsConsentCookie(bool $statistics = true, bool $personalization = false, bool $marketing = false): string
{
    return json_encode([
        'v' => app(ConsentState::class)->currentVersion(),
        'p' => $personalization,
        'm' => $marketing,
        's' => $statistics,
    ], JSON_THROW_ON_ERROR);
}

function seedActiveFaunaRecord(string $legacyId = 'FN0001', string $name = 'Neon Innesa'): void
{
    $batch = Batch::query()->active()->first() ?? Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'checksum' => 'telemetry-test',
        'files' => [],
        'counts' => ['fauna' => 1],
        'errors' => [],
        'activated_at' => now(),
    ]);

    $record = catalogRecord(Area::Fauna, $legacyId);
    Entry::firstOrCreate(
        ['batch_id' => $batch->id, 'record_id' => $record->id],
        [
            'position' => 1,
            'name_pl' => $name,
            'name_latin' => 'Paracheirodon innesi',
            'fields' => [
                'Typ' => 'Ryba',
                'Wielkość' => 'do 3 cm',
                'Temperatura' => '22-25,5 °C',
                'pH' => '<6,8',
                'Temperament' => 'Spokojny',
                'Strefa' => 'Środek',
                'Region' => 'Ameryka Południowa',
                'WielkośćAkwarium' => 'Małe (40L - 100L)',
                'TypAkwarium' => 'Ogólne / Towarzyskie',
            ],
            'tokens' => [
                'Typ' => ['Ryba'],
                'Wielkość' => ['do 3 cm'],
                'Temperatura' => ['22-25,5 °C'],
                'pH' => ['<6,8'],
                'Temperament' => ['Spokojny'],
                'Strefa' => ['Środek'],
                'Region' => ['Ameryka Południowa'],
                'WielkośćAkwarium' => ['Małe (40L - 100L)'],
                'TypAkwarium' => ['Ogólne / Towarzyskie'],
            ],
            'search_text' => Str::lower($name).' paracheirodon innesi '.Str::lower($legacyId),
        ],
    );
}

it('does not record events or set the statistics session cookie without statistics consent', function () {
    $result = app(RecordEvent::class)->handle(new RecordEventData(
        eventName: FunnelEvent::HomeVisit->value,
        sessionId: Str::uuid()->toString(),
        channel: AnalyticsChannel::Web,
        consentStatistics: false,
    ));

    expect($result)->toBeNull()
        ->and(AnalyticsEvent::count())->toBe(0);

    $response = $this->get('/')->assertOk();
    $response->assertCookieMissing(ConsentState::STATISTICS_COOKIE);
    expect(AnalyticsEvent::count())->toBe(0);

    $otherConsent = statsConsentCookie(statistics: false, personalization: true, marketing: true);
    $this->withCookie(ConsentState::COOKIE_NAME, $otherConsent)
        ->get('/')
        ->assertOk()
        ->assertCookieMissing(ConsentState::STATISTICS_COOKIE);

    expect(AnalyticsEvent::count())->toBe(0);
});

it('records web events with a first-party UUID session cookie after statistics consent and forgets it on revocation', function () {
    $consentCookie = statsConsentCookie(statistics: true);

    $homeResponse = $this->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->get('/')
        ->assertOk();

    $rawSessionCookie = $homeResponse->getCookie(ConsentState::STATISTICS_COOKIE, false);
    expect($rawSessionCookie)->not->toBeNull()
        ->and($rawSessionCookie->isHttpOnly())->toBeTrue();

    $homeEvent = AnalyticsEvent::first();
    expect($homeEvent)->not->toBeNull()
        ->and($homeEvent->event_name)->toBe(FunnelEvent::HomeVisit->value)
        ->and($homeEvent->channel)->toBe(AnalyticsChannel::Web)
        ->and($homeEvent->user_id)->toBeNull()
        ->and(Str::isUuid($homeEvent->session_id))->toBeTrue();

    $sessionId = $homeEvent->session_id;

    $this->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->get('/dobor')
        ->assertOk();

    $advisorStart = AnalyticsEvent::where('event_name', FunnelEvent::AdvisorStart->value)->first();
    expect($advisorStart)->not->toBeNull()
        ->and($advisorStart->session_id)->toBe($sessionId)
        ->and($advisorStart->properties)->toBe(['mode' => 'drop']);

    $revoke = $this->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->from('/')
        ->post('/zgoda-ciasteczka', ['action' => 'necessary'])
        ->assertRedirect('/');

    $revoke->assertCookieExpired(ConsentState::STATISTICS_COOKIE);
});

it('records funnel steps across web actions and only logs first tank and first measurement once per user', function () {
    seedActiveFaunaRecord('FN0001', 'Neon Innesa');
    $consentCookie = statsConsentCookie(statistics: true);
    $sessionId = Str::uuid()->toString();

    $user = aquarist(fishroom: true);

    // Registration and email verification under consented web request
    $this->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->get('/');

    $registered = app(RegisterAccount::class)->handle(new RegisterAccountData(
        type: AccountType::Aquarist,
        name: 'Jan Akwarysta',
        email: 'jan.telemetria@example.com',
        password: 'bezpieczne-haslo-123',
        newsletter: false,
        ip: '127.0.0.1',
    ));
    expect($registered)->not->toBeNull();

    app(ActivateAccount::class)->handle($registered);

    expect(AnalyticsEvent::where('event_name', FunnelEvent::Registration->value)->where('user_id', $registered->id)->count())->toBe(1)
        ->and(AnalyticsEvent::where('event_name', FunnelEvent::EmailVerified->value)->where('user_id', $registered->id)->count())->toBe(1);

    // First tank vs second tank, first measurement vs second measurement
    $tank1 = tankFor($user, 'Pierwszy zbiornik');
    $tank2 = tankFor($user, 'Drugi zbiornik');
    measure($user, $tank1->id, ['ph' => '7.0']);
    measure($user, $tank2->id, ['ph' => '7.2']);

    expect(AnalyticsEvent::where('event_name', FunnelEvent::FirstTank->value)->where('user_id', $user->id)->count())->toBe(1)
        ->and(AnalyticsEvent::where('event_name', FunnelEvent::FirstMeasurement->value)->where('user_id', $user->id)->count())->toBe(1);

    // Advisor Tank result
    $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->get('/doradca/moj-zbiornik?tank='.$tank1->id)
        ->assertOk();

    expect(AnalyticsEvent::where('event_name', FunnelEvent::AdvisorResult->value)->where('user_id', $user->id)->count())->toBe(1);

    // Offer click, cart add, and order placed
    [$shop, $owner, $location] = openShop();
    $shop->forceFill(['state' => ShopState::Active])->save();
    $offer = publishedOffer($owner, $shop, $location, 'FN0001', qty: 5);
    $slug = PublicOffer::slugFor('Neon Innesa');

    $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->get("/oferta/{$offer->id}-{$slug}")
        ->assertOk();

    $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->post('/koszyk', ['offer_id' => $offer->id, 'qty' => 1])
        ->assertRedirect('/koszyk');

    $this->actingAs($user)
        ->withCookie(ConsentState::COOKIE_NAME, $consentCookie)
        ->withCookie(ConsentState::STATISTICS_COOKIE, $sessionId)
        ->post('/koszyk/wyslij', [
            'key' => Str::uuid()->toString(),
            'phone' => '500600700',
            'living_notice' => '1',
        ])
        ->assertRedirect('/zamowienia');

    expect(AnalyticsEvent::where('event_name', FunnelEvent::OfferClick->value)->where('user_id', $user->id)->count())->toBe(1)
        ->and(AnalyticsEvent::where('event_name', FunnelEvent::CartAdd->value)->where('user_id', $user->id)->count())->toBe(1)
        ->and(AnalyticsEvent::where('event_name', FunnelEvent::OrderPlaced->value)->where('user_id', $user->id)->count())->toBe(1);
});

it('rejects unknown event names and disallowed property keys or PII-like values', function () {
    $record = app(RecordEvent::class);
    $sessionId = Str::uuid()->toString();

    expect(fn () => $record->handle(new RecordEventData(
        eventName: 'unknown_custom_event',
        sessionId: $sessionId,
        channel: AnalyticsChannel::Web,
        consentStatistics: true,
    )))->toThrow(ValidationException::class);

    foreach (['ip', 'user_agent', 'email', 'content', 'unknown_key'] as $badKey) {
        expect(fn () => $record->handle(new RecordEventData(
            eventName: FunnelEvent::HomeVisit->value,
            sessionId: $sessionId,
            channel: AnalyticsChannel::Web,
            consentStatistics: true,
            properties: [$badKey => 'value'],
        )))->toThrow(ValidationException::class);
    }

    expect(fn () => $record->handle(new RecordEventData(
        eventName: FunnelEvent::HomeVisit->value,
        sessionId: $sessionId,
        channel: AnalyticsChannel::Web,
        consentStatistics: true,
        properties: ['source' => 'user@example.com'],
    )))->toThrow(ValidationException::class);

    expect(AnalyticsEvent::count())->toBe(0);
});

it('handles mobile API POST /api/v1/events for guests, authenticated users, consent off, batch validation and rate limit', function () {
    $installationId = Str::uuid()->toString();

    // Without consent -> 204 and nothing recorded
    $this->postJson('/api/v1/events', [
        'consent_statistics' => false,
        'installation_id' => $installationId,
        'events' => [['name' => FunnelEvent::HomeVisit->value]],
    ])->assertNoContent();

    $this->postJson('/api/v1/events', [
        'installation_id' => $installationId,
        'events' => [['name' => FunnelEvent::HomeVisit->value]],
    ])->assertNoContent();

    expect(AnalyticsEvent::count())->toBe(0);

    // Guest mode with consent -> 201 and batch stored with channel=app, user_id=null
    $this->postJson('/api/v1/events', [
        'consent_statistics' => true,
        'installation_id' => $installationId,
        'app_version' => '1.2.0',
        'events' => [
            ['name' => FunnelEvent::HomeVisit->value, 'properties' => ['screen' => 'start']],
            ['name' => FunnelEvent::AdvisorStart->value, 'properties' => ['mode' => 'drop']],
            ['name' => FunnelEvent::ProTrialStart->value, 'properties' => ['plan' => 'pro']],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.recorded', 3)
        ->assertHeader('X-RateLimit-Limit')
        ->assertHeader('X-Min-App-Version');

    expect(AnalyticsEvent::count())->toBe(3)
        ->and(AnalyticsEvent::where('channel', AnalyticsChannel::App->value)->where('session_id', $installationId)->whereNull('user_id')->where('app_version', '1.2.0')->count())->toBe(3);

    // Authenticated mobile user -> user_id recorded
    $user = aquarist();
    $issued = app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Pixel 9'));

    $this->withToken($issued->plainTextToken)
        ->postJson('/api/v1/events', [
            'consent_statistics' => true,
            'installation_id' => $installationId,
            'app_version' => '1.2.0',
            'events' => [
                ['name' => FunnelEvent::ProPurchase->value, 'properties' => ['plan' => 'pro']],
            ],
        ])->assertCreated()
        ->assertJsonPath('data.recorded', 1);

    expect(AnalyticsEvent::where('event_name', FunnelEvent::ProPurchase->value)->where('user_id', $user->id)->count())->toBe(1);

    $this->withoutToken();

    // Unknown event name or disallowed property key -> 422 and nothing from the batch saved
    $before = AnalyticsEvent::count();

    $this->postJson('/api/v1/events', [
        'consent_statistics' => true,
        'installation_id' => $installationId,
        'events' => [
            ['name' => FunnelEvent::HomeVisit->value],
            ['name' => 'not_allowed'],
        ],
    ])->assertUnprocessable();

    $this->postJson('/api/v1/events', [
        'consent_statistics' => true,
        'installation_id' => $installationId,
        'events' => [
            ['name' => FunnelEvent::HomeVisit->value],
            ['name' => FunnelEvent::OfferClick->value, 'properties' => ['email' => 'a@b.pl']],
        ],
    ])->assertUnprocessable();

    // Batch > 20 events -> 422
    $tooMany = array_fill(0, 21, ['name' => FunnelEvent::HomeVisit->value]);
    $this->postJson('/api/v1/events', [
        'consent_statistics' => true,
        'installation_id' => $installationId,
        'events' => $tooMany,
    ])->assertUnprocessable();

    expect(AnalyticsEvent::count())->toBe($before);

    // Rate limit via mobile.api.rate (SettingKey::MobileApi requests_per_minute)
    $mobileConfig = SettingKey::MobileApi->default();
    $mobileConfig['requests_per_minute'] = 10;
    shopSetting(SettingKey::MobileApi, $mobileConfig);

    $rateGuestId = Str::uuid()->toString();
    // Gość jest limitowany po IP (nie po installation_id), więc osobne IP daje czysty budżet.
    $this->withServerVariables(['REMOTE_ADDR' => '10.7.7.7']);
    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/v1/events', [
            'consent_statistics' => false,
            'installation_id' => $rateGuestId,
        ])->assertNoContent();
    }

    $this->postJson('/api/v1/events', [
        'consent_statistics' => false,
        'installation_id' => $rateGuestId,
    ])->assertTooManyRequests()
        ->assertJsonPath('error.code', 'rate_limit_exceeded')
        ->assertHeader('Retry-After');
});

it('purges analytics events older than the configured retention period', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));

    $record = app(RecordEvent::class);
    $old = $record->handle(new RecordEventData(
        eventName: FunnelEvent::HomeVisit->value,
        sessionId: Str::uuid()->toString(),
        channel: AnalyticsChannel::Web,
        consentStatistics: true,
        occurredAt: now()->utc()->subMonthsNoOverflow(14),
    ));
    $recent = $record->handle(new RecordEventData(
        eventName: FunnelEvent::HomeVisit->value,
        sessionId: Str::uuid()->toString(),
        channel: AnalyticsChannel::App,
        consentStatistics: true,
        occurredAt: now()->utc()->subMonthsNoOverflow(12),
    ));

    $this->artisan('analytics:purge')
        ->expectsOutput('Liczba usuniętych zdarzeń: 1')
        ->assertExitCode(0);

    expect(AnalyticsEvent::find($old->id))->toBeNull()
        ->and(AnalyticsEvent::find($recent->id))->not->toBeNull();

    shopSetting(SettingKey::AnalyticsRetentionMonths, 6);
    expect(app(PurgeAnalyticsEvents::class)->handle())->toBe(1)
        ->and(AnalyticsEvent::count())->toBe(0);

    Carbon::setTestNow();
});

it('detaches user_id from analytics events when an account is deleted', function () {
    $user = aquarist();
    $other = aquarist();

    $record = app(RecordEvent::class);
    $userEvent = $record->handle(new RecordEventData(
        eventName: FunnelEvent::Registration->value,
        sessionId: Str::uuid()->toString(),
        channel: AnalyticsChannel::Web,
        consentStatistics: true,
        userId: $user->id,
    ));
    $otherEvent = $record->handle(new RecordEventData(
        eventName: FunnelEvent::Registration->value,
        sessionId: Str::uuid()->toString(),
        channel: AnalyticsChannel::Web,
        consentStatistics: true,
        userId: $other->id,
    ));

    app(DeleteAccount::class)->handle($user, 'password');

    $userEvent->refresh();
    $otherEvent->refresh();

    expect($userEvent->user_id)->toBeNull()
        ->and($otherEvent->user_id)->toBe($other->id);
});

it('restricts the admin funnel report and page to admins via ResolveAccess and computes unique sessions and conversions', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
    shopSetting(SettingKey::AdminTwoFactorRequired, false);

    $aquarist = aquarist();
    $admin = User::factory()->admin()->create();

    expect(fn () => app(BuildFunnelReport::class)->handle($aquarist, 30))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($aquarist, 'web')
        ->get('/admin/lejek')
        ->assertForbidden();

    $record = app(RecordEvent::class);
    $webS1 = Str::uuid()->toString();
    $webS2 = Str::uuid()->toString();
    $appS1 = Str::uuid()->toString();
    $oldSession = Str::uuid()->toString();

    // 2 unique web sessions on home_visit (with duplicate event on webS1), 1 app session -> 3 total
    $record->handle(new RecordEventData(FunnelEvent::HomeVisit->value, $webS1, AnalyticsChannel::Web, true, occurredAt: now()->subDays(2)));
    $record->handle(new RecordEventData(FunnelEvent::HomeVisit->value, $webS1, AnalyticsChannel::Web, true, occurredAt: now()->subDays(2)->addMinute()));
    $record->handle(new RecordEventData(FunnelEvent::HomeVisit->value, $webS2, AnalyticsChannel::Web, true, occurredAt: now()->subDays(10)));
    $record->handle(new RecordEventData(FunnelEvent::HomeVisit->value, $appS1, AnalyticsChannel::App, true, occurredAt: now()->subDays(3)));

    // 1 web session + 1 app session on advisor_start -> 2 total (66.7% from 3; 50.0% web; 100.0% app)
    $record->handle(new RecordEventData(FunnelEvent::AdvisorStart->value, $webS1, AnalyticsChannel::Web, true, occurredAt: now()->subDays(2)));
    $record->handle(new RecordEventData(FunnelEvent::AdvisorStart->value, $appS1, AnalyticsChannel::App, true, occurredAt: now()->subDays(3)));

    // 1 web session on advisor_result -> 1 total (50.0% from 2)
    $record->handle(new RecordEventData(FunnelEvent::AdvisorResult->value, $webS1, AnalyticsChannel::Web, true, occurredAt: now()->subDays(2)));

    // Event outside 30-day window (45 days ago) -> only in 90-day report
    $record->handle(new RecordEventData(FunnelEvent::HomeVisit->value, $oldSession, AnalyticsChannel::Web, true, occurredAt: now()->subDays(45)));

    $report30 = app(BuildFunnelReport::class)->handle($admin, 30);
    $stepsByEvent = collect($report30->steps)->keyBy(fn ($step) => $step->event->value);

    expect($stepsByEvent['home_visit']->totalSessions)->toBe(3)
        ->and($stepsByEvent['home_visit']->webSessions)->toBe(2)
        ->and($stepsByEvent['home_visit']->appSessions)->toBe(1)
        ->and($stepsByEvent['home_visit']->stepConversionPercent)->toBeNull()
        ->and($stepsByEvent['advisor_start']->totalSessions)->toBe(2)
        ->and($stepsByEvent['advisor_start']->stepConversionPercent)->toBe(66.7)
        ->and($stepsByEvent['advisor_start']->webConversionPercent)->toBe(50.0)
        ->and($stepsByEvent['advisor_start']->appConversionPercent)->toBe(100.0)
        ->and($stepsByEvent['advisor_result']->totalSessions)->toBe(1)
        ->and($stepsByEvent['advisor_result']->stepConversionPercent)->toBe(50.0)
        ->and($stepsByEvent['registration']->totalSessions)->toBe(0)
        ->and($stepsByEvent['email_verified']->stepConversionPercent)->toBeNull();

    $report7 = app(BuildFunnelReport::class)->handle($admin, 7);
    expect($report7->steps[0]->totalSessions)->toBe(2)
        ->and($report7->steps[0]->webSessions)->toBe(1);

    $report90 = app(BuildFunnelReport::class)->handle($admin, 90);
    expect($report90->steps[0]->totalSessions)->toBe(4)
        ->and($report90->steps[0]->webSessions)->toBe(3);

    $this->actingAs($admin, 'admin')
        ->get('/admin/lejek')
        ->assertOk()
        ->assertSee('Lejek')
        ->assertSee('Wejście na stronę główną')
        ->assertSee('Start Doradcy')
        ->assertSee('66,7')
        ->assertSee('brak danych');

    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');
    Filament::bootCurrentPanel();

    Livewire::test(FunnelPage::class)
        ->assertSee('66,7')
        ->call('setChannel', 'web')
        ->assertSee('50,0')
        ->call('setDays', 7)
        ->assertSet('days', 7);

    Carbon::setTestNow();
});

it('documents statistics telemetry and cookie on /prywatnosc', function () {
    shopSetting(SettingKey::AnalyticsRetentionMonths, 13);

    $this->get('/prywatnosc')
        ->assertOk()
        ->assertSee('Statystyki i pomiar lejka')
        ->assertSee(ConsentState::STATISTICS_COOKIE)
        ->assertSee('13 miesięcy');
});
