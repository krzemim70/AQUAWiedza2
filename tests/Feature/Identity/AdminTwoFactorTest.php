<?php

use App\Domain\Settings\SettingKey;
use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\SettingsPage;
use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel('admin');
});

it('allows optional two-factor setup and enforces the setting immediately after it is enabled in the panel', function () {
    $this->travelTo(now()->startOfMinute());
    $admin = User::factory()->admin()->create();

    Livewire::test(AdminLogin::class)
        ->set(['data.email' => $admin->email, 'data.password' => 'password'])
        ->call('authenticate')
        ->assertRedirect();

    $setupUrl = '/admin/multi-factor-authentication/set-up';
    $profileUrl = route('filament.admin.auth.profile');
    $this->get('/admin')->assertRedirect($setupUrl);

    shopSetting(SettingKey::AdminTwoFactorRequired, false);

    $this->get('/admin')->assertOk();
    $this->get($setupUrl)->assertOk()->assertSee('Skonfiguruj uwierzytelnianie dwuskładnikowe');
    $this->get($profileUrl)->assertOk()->assertSee('Aplikacja uwierzytelniająca');

    $key = SettingKey::AdminTwoFactorRequired;
    $this->get('/admin/ustawienia')->assertOk()->assertSee($key->label())->assertSee('Domyślnie włączone na produkcji; wyłączaj wyłącznie lokalnie.');
    Livewire::test(SettingsPage::class)
        ->callTableAction('change', $key->value, [
            'value' => true,
            'effective_from' => now()->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i'),
            'reason' => 'Przygotowanie startu',
        ])
        ->assertHasNoTableActionErrors();

    $this->get('/admin')->assertRedirect($setupUrl);
    $this->get('/admin/uzytkownicy')->assertRedirect($setupUrl);
    $this->get($profileUrl)->assertRedirect($setupUrl);
    $this->get($setupUrl)->assertOk()->assertSee('Skonfiguruj uwierzytelnianie dwuskładnikowe');

    $admin->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());
    Auth::forgetGuards();
    $this->get('/admin')->assertRedirect('/admin/login');
});

it('asks for a code after the password and opens the panel after a valid code', function () {
    $admin = User::factory()->admin()->create();
    $totp = AppAuthentication::make();
    $admin->saveAppAuthenticationSecret($totp->generateSecret());

    $login = Livewire::test(AdminLogin::class)
        ->set(['data.email' => $admin->email, 'data.password' => 'password'])
        ->call('authenticate')
        ->assertHasNoErrors()
        ->assertNoRedirect();
    $this->assertGuest('admin');
    $this->get('/admin')->assertRedirect('/admin/login');

    $login->set('data.multiFactor.app.code', $totp->getCurrentCode($admin))
        ->call('authenticate')
        ->assertHasNoErrors()
        ->assertRedirect();

    $this->assertAuthenticatedAs($admin, 'admin');
    $this->get('/admin')->assertOk();
});

it('cannot use the public login session as the administrative second factor', function () {
    $admin = User::factory()->admin()->create();
    $admin->saveAppAuthenticationSecret(AppAuthentication::make()->generateSecret());

    $this->post('/logowanie', ['email' => $admin->email, 'password' => 'password'])->assertRedirect('/admin');
    $this->assertAuthenticatedAs($admin, 'web');
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->assertGuest('admin');
});
