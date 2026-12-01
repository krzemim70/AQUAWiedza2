<?php

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\SettingVersion;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\AcceptShopDpa;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopDpaAcceptance;
use App\Filament\Auth\AdminLogin;
use App\Filament\Resources\ShopDpa\Pages\ListShopDpa;
use App\Filament\Shop\Pages\ShopDpa;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(fn () => Carbon::setTestNow('2026-06-01 12:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('forbids staff and outsiders from accepting shop DPA and lets the owner accept idempotently with activity log', function () {
    [$shop, $owner] = openShop();
    $staff = staffOf($shop, $owner);
    [, $otherOwner] = openShop('7740001454', 'Drugi');

    $accept = app(AcceptShopDpa::class);

    expect(fn () => $accept->handle($staff, $shop))->toThrow(AuthorizationException::class)
        ->and(fn () => $accept->handle($otherOwner, $shop))->toThrow(AuthorizationException::class);

    $first = $accept->handle($owner, $shop);
    $second = $accept->handle($owner, $shop);

    expect($first->id)->toBe($second->id)
        ->and($first->version)->toBe('1.0')
        ->and($first->accepted_by)->toBe($owner->id)
        ->and(ShopDpaAcceptance::where('shop_id', $shop->id)->count())->toBe(1)
        ->and(Activity::where('subject_type', Shop::class)->where('subject_id', $shop->id)->where('description', 'like', '%RODO%')->count())->toBe(1);
});

it('rejects accepting an outdated DPA version and requires re-acceptance when a new version becomes effective', function () {
    [$shop, $owner] = openShop();
    $admin = User::factory()->admin()->create();
    $access = app(Access::class);
    $accept = app(AcceptShopDpa::class);
    $resolve = app(ResolveAccess::class);

    $deniedWrite = $resolve->handle($owner, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);

    expect($access->canWriteBackoffice($shop, $owner))->toBeFalse()
        ->and($deniedWrite->allowed)->toBeFalse()
        ->and($deniedWrite->reason)->toBe('dpa_required')
        ->and($resolve->handle($owner, Feature::ShopBackofficeRead, ['shop_id' => $shop->id])->allowed)->toBeTrue();

    $accept->handle($owner, $shop, '1.0');
    expect($access->canWriteBackoffice($shop, $owner))->toBeTrue();

    app(ChangeSetting::class)->handle(new ChangeSettingData(
        $admin,
        SettingKey::ShopDpaTerms,
        [
            'version' => '2.0',
            'title' => 'Umowa powierzenia RODO v2',
            'summary' => 'Nowa lista podwykonawców.',
            'body' => str_repeat('Zaktualizowana treść umowy powierzenia danych. ', 3),
        ],
        'aktualizacja RODO',
    ));

    expect(fn () => $accept->handle($owner, $shop, '1.0'))->toThrow(ValidationException::class)
        ->and($access->canWriteBackoffice($shop, $owner))->toBeFalse()
        ->and($access->canReadBackoffice($shop, $owner))->toBeTrue();

    $v2Acceptance = $accept->handle($owner, $shop, '2.0');
    expect($v2Acceptance->version)->toBe('2.0')
        ->and($access->canWriteBackoffice($shop, $owner))->toBeTrue();
});

it('blocks backoffice writes after grace_days when pilot_free is false while keeping read access during export_only_days', function () {
    [$shop, $owner] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
        'trial_days' => 60,
        'grace_days' => 14,
        'export_only_days' => 90,
    ]);

    $access = app(Access::class);
    $resolve = app(ResolveAccess::class);

    // W okresie próbnym (dzień 10)
    Carbon::setTestNow('2026-06-11 12:00:00');
    expect($access->canWriteBackoffice($shop, $owner))->toBeTrue()
        ->and($access->canReadBackoffice($shop, $owner))->toBeTrue()
        ->and($resolve->handle($owner, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id])->allowed)->toBeTrue();

    // W oknie karencji grace_days (dzień 65 = 5 dni po końcu 60-dniowego okresu próbnego)
    Carbon::setTestNow('2026-08-05 12:00:00');
    expect($access->canWriteBackoffice($shop, $owner))->toBeTrue()
        ->and($access->canReadBackoffice($shop, $owner))->toBeTrue();

    // Po upływie grace_days (dzień 75), w oknie export_only_days
    Carbon::setTestNow('2026-08-15 12:00:00');
    expect($access->canWriteBackoffice($shop, $owner))->toBeFalse()
        ->and($access->canWriteBackoffice($shop))->toBeFalse()
        ->and($access->canReadBackoffice($shop, $owner))->toBeTrue()
        ->and(fn () => $access->authorizeBackofficeWrite($owner, $shop))->toThrow(AuthorizationException::class);

    $writeDecision = $resolve->handle($owner, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
    $readDecision = $resolve->handle($owner, Feature::ShopBackofficeRead, ['shop_id' => $shop->id]);
    expect($writeDecision->allowed)->toBeFalse()
        ->and($writeDecision->reason)->toBe('backoffice_read_only')
        ->and($readDecision->allowed)->toBeTrue()
        ->and($readDecision->reason)->toBe('backoffice_export_only');

    // Po upływie export_only_days (dzień 165 = 60 + 14 + 90 + 1)
    Carbon::setTestNow('2026-11-13 12:00:00');
    expect($access->canWriteBackoffice($shop, $owner))->toBeFalse()
        ->and($access->canReadBackoffice($shop, $owner))->toBeFalse()
        ->and(fn () => $access->authorizeBackofficeRead($owner, $shop))->toThrow(AuthorizationException::class);
});

it('handles showcase plan, suspended shop and missing shop context in ResolveAccess', function () {
    [$shop, $owner] = openShop();
    app(AcceptShopDpa::class)->handle($owner, $shop);

    $resolve = app(ResolveAccess::class);
    $access = app(Access::class);

    expect($resolve->handle($owner, Feature::ShopBackofficeWrite)->reason)->toBe('shop_required')
        ->and($resolve->handle(aquarist(), Feature::ShopBackofficeWrite, ['shop_id' => $shop->id])->reason)->toBe('not_shop');

    shopSetting(SettingKey::ShopBilling, [
        ...SettingKey::ShopBilling->default(),
        'pilot_free' => false,
    ]);
    $shop->forceFill(['billing_plan' => 'showcase'])->save();

    expect($access->canWriteBackoffice($shop, $owner))->toBeFalse()
        ->and($access->canReadBackoffice($shop, $owner))->toBeFalse();

    $shop->forceFill(['billing_plan' => 'backoffice', 'plan_ends_at' => now()->addDays(10)])->save();
    app(SuspendShop::class)->handle(User::factory()->admin()->create(), $shop, 'kontrola');

    expect($access->canWriteBackoffice($shop->refresh(), $owner))->toBeFalse()
        ->and($access->canReadBackoffice($shop, $owner))->toBeTrue();
});

it('renders the shop panel DPA screen and allows only the owner to accept via HTTP POST', function () {
    [$shop, $owner] = openShop();
    $staff = staffOf($shop, $owner);
    [, $otherOwner] = openShop('7740001454', 'Drugi');

    $url = ShopDpa::getUrl(panel: 'shop', tenant: $shop);
    $postUrl = route('shop.dpa.accept', $shop);

    $this->actingAs($staff)
        ->get($url)
        ->assertOk()
        ->assertSee('projekt do weryfikacji prawnika')
        ->assertSee('Akceptacji umowy powierzenia może dokonać wyłącznie właściciel sklepu.');

    $this->actingAs($staff)
        ->post($postUrl, ['accepted' => '1', 'version' => '1.0'])
        ->assertForbidden();

    $this->actingAs($otherOwner)->get($url)->assertNotFound();
    $this->actingAs($otherOwner)->post($postUrl, ['accepted' => '1', 'version' => '1.0'])->assertForbidden();

    $this->actingAs($owner)
        ->from($url)
        ->post($postUrl, ['version' => '1.0'])
        ->assertSessionHasErrors('accepted');

    $this->actingAs($owner)
        ->post($postUrl, ['accepted' => '1', 'version' => '1.0'])
        ->assertRedirect($url);

    $this->actingAs($owner)
        ->get($url)
        ->assertOk()
        ->assertSee('Aktualna wersja umowy powierzenia (1.0) jest zaakceptowana');
});

it('lets admin view and publish ShopDpaTerms versions in /admin', function () {
    $user = aquarist();
    $admin = User::factory()->admin()->create();
    $admin->saveAppAuthenticationSecret('TESTSECRET123456');

    $this->actingAs($user)
        ->get('/admin/umowa-powierzenia')
        ->assertForbidden();

    $this->actingAs($admin, 'admin')
        ->withSession([AdminLogin::VERIFIED_SECRET => hash('sha256', 'TESTSECRET123456')])
        ->get('/admin/umowa-powierzenia')
        ->assertOk()
        ->assertSee('Umowa powierzenia RODO');

    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');

    Livewire::test(ListShopDpa::class)
        ->callAction('publish', [
            'version' => '2.0',
            'title' => 'Umowa powierzenia RODO — wersja 2.0',
            'summary' => 'Doprecyzowanie zakresu podpowierzenia.',
            'body' => str_repeat('Pełna treść umowy powierzenia danych RODO. ', 3),
            'effective_from' => now()->timezone(config('app.display_timezone'))->toDateTimeString(),
            'reason' => 'aktualizacja po weryfikacji prawnej',
        ])
        ->assertHasNoActionErrors();

    expect(SettingVersion::where('key', SettingKey::ShopDpaTerms->value)->count())->toBe(1);

    Livewire::test(ListShopDpa::class)
        ->callAction('publish', [
            'version' => '2.0',
            'title' => 'Duplikat',
            'summary' => 'Próba ponownego użycia tej samej wersji.',
            'body' => str_repeat('Pełna treść umowy powierzenia danych RODO. ', 3),
            'effective_from' => now()->addHour()->timezone(config('app.display_timezone'))->toDateTimeString(),
            'reason' => 'duplikat',
        ]);

    expect(SettingVersion::where('key', SettingKey::ShopDpaTerms->value)->count())->toBe(1);
});
