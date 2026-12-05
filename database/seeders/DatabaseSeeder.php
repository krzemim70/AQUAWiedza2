<?php

namespace Database\Seeders;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Settings\SettingVersion;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** Lokalny admin deweloperski z DEV_ADMIN_EMAIL / DEV_ADMIN_PASSWORD (.env); tylko APP_ENV=local. */
    public function run(): void
    {
        $email = config('app.dev_admin_email');
        $password = config('app.dev_admin_password');

        if (! app()->isLocal() || ! is_string($email) || ! is_string($password) || $password === '') {
            return;
        }

        $admin = User::updateOrCreate(['email' => $email], ['name' => 'Admin (lokalny)', 'password' => $password]);
        $admin->forceFill(['is_admin' => true, 'email_verified_at' => $admin->email_verified_at ?? now()])->save();

        if (! SettingVersion::query()->where('key', SettingKey::AdminTwoFactorRequired->value)->exists()) {
            SettingVersion::create([
                'key' => SettingKey::AdminTwoFactorRequired->value,
                'value' => false,
                'effective_from' => now(),
                'created_by' => $admin->id,
                'reason' => 'Wyłączenie wymogu 2FA dla lokalnego środowiska deweloperskiego.',
            ]);
            app(Settings::class)->forget(SettingKey::AdminTwoFactorRequired);
        }
    }
}
