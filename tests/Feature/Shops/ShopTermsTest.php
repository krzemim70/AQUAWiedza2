<?php

use App\Domain\Shops\Actions\PublishShopTermsVersion;
use App\Domain\Shops\Actions\SuspendShop;
use App\Domain\Shops\Data\PublishShopTermsData;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\ShopTermsVersion;
use App\Domain\Shops\Notifications\ShopTermsChangedNotice;
use App\Filament\Auth\AdminLogin;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

function publishShopTerms(User $admin, string $version, Carbon $effectiveFrom, string $summary = 'Zmiana zasad współpracy.'): ShopTermsVersion
{
    return app(PublishShopTermsVersion::class)->handle($admin, new PublishShopTermsData(
        version: $version,
        title: 'Regulamin dla Sklepów',
        summary: $summary,
        body: str_repeat('Pełna treść regulaminu dla sklepów. ', 3),
        effectiveFrom: $effectiveFrom,
    ));
}

beforeEach(fn () => Carbon::setTestNow('2026-06-01 12:00:00'));
afterEach(fn () => Carbon::setTestNow());

it('publishes the first version immediately and renders it on the public page', function () {
    $this->get(route('shops.terms.show'))
        ->assertOk()
        ->assertSee('Regulamin w przygotowaniu');

    $admin = User::factory()->admin()->create();
    $v1 = publishShopTerms($admin, '1.0', now(), 'Pierwsze wydanie regulaminu.');

    expect($v1->version)->toBe('1.0')
        ->and(ShopTermsVersion::currentAt()?->id)->toBe($v1->id)
        ->and(ShopTermsVersion::upcomingAt())->toBeNull();

    $this->get(route('shops.terms.show'))
        ->assertOk()
        ->assertSee('Wersja 1.0')
        ->assertSee('Pierwsze wydanie regulaminu.');
});

it('enforces at least 15 days notice for subsequent versions and switches currentAt after effective_from', function () {
    $admin = User::factory()->admin()->create();
    $v1 = publishShopTerms($admin, '1.0', now(), 'Wersja startowa.');

    expect(fn () => publishShopTerms($admin, '2.0', now()->addDays(14)))
        ->toThrow(ValidationException::class);

    $v2 = publishShopTerms($admin, '2.0', now()->addDays(15)->addMinute(), 'Aktualizacja terminów P2B.');

    expect(ShopTermsVersion::currentAt()?->id)->toBe($v1->id)
        ->and(ShopTermsVersion::upcomingAt()?->id)->toBe($v2->id);

    $this->get(route('shops.terms.show'))
        ->assertOk()
        ->assertSee('Wersja 1.0')
        ->assertSee('Zaplanowana zmiana regulaminu (wersja 2.0)')
        ->assertSee('Aktualizacja terminów P2B.');

    $this->get(route('shops.terms.show', ['wersja' => '2.0']))
        ->assertOk()
        ->assertSee('Wersja 2.0');

    Carbon::setTestNow(now()->addDays(16));

    expect(ShopTermsVersion::currentAt()?->id)->toBe($v2->id)
        ->and(ShopTermsVersion::upcomingAt())->toBeNull();
});

it('queues ShopTermsChangedNotice only after commit to active, preparation and suspended shop owners', function () {
    Notification::fake();

    $admin = User::factory()->admin()->create();
    [$prepShop, $prepOwner] = openShop('5260250274', 'Sklep Przygotowanie');
    [$activeShop, $activeOwner] = openShop('7740001454', 'Sklep Aktywny');
    $activeShop->forceFill(['state' => ShopState::Active])->save();
    [$suspendedShop, $suspendedOwner] = openShop('5213017228', 'Sklep Wstrzymany');
    $suspendedShop->forceFill(['state' => ShopState::Active])->save();
    app(SuspendShop::class)->handle($admin, $suspendedShop, 'kontrola');
    [$endedShop, $endedOwner] = openShop('5252344078', 'Sklep Zakończony');
    $endedShop->forceFill(['state' => ShopState::Ended])->save();
    $aquarist = aquarist();

    publishShopTerms($admin, '1.0', now(), 'Wersja startowa.');
    Notification::assertNothingSent();

    try {
        DB::transaction(function () use ($admin): void {
            publishShopTerms($admin, '2.0', now()->addDays(15)->addMinute(), 'Wycofana zmiana.');
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Notification::assertNothingSent();

    $v2 = publishShopTerms($admin, '2.0', now()->addDays(15)->addMinute(), 'Nowe zasady.');

    Notification::assertSentTo([$prepOwner, $activeOwner, $suspendedOwner], ShopTermsChangedNotice::class);
    Notification::assertNotSentTo($endedOwner, ShopTermsChangedNotice::class);
    Notification::assertNotSentTo($aquarist, ShopTermsChangedNotice::class);
    expect($v2->refresh()->notified_at)->not->toBeNull();
});

it('forbids regular users from publishing terms and accessing the admin resource', function () {
    $user = aquarist();
    $admin = User::factory()->admin()->create();

    expect(fn () => publishShopTerms($user, '1.0', now()))->toThrow(AuthorizationException::class);

    $this->actingAs($user)
        ->get('/admin/regulamin-sklepow')
        ->assertForbidden();

    $admin->saveAppAuthenticationSecret('TESTSECRET123456');

    $this->actingAs($admin, 'admin')
        ->withSession([AdminLogin::VERIFIED_SECRET => hash('sha256', 'TESTSECRET123456')])
        ->get('/admin/regulamin-sklepow')
        ->assertOk()
        ->assertSee('Regulamin dla sklepów');
});
