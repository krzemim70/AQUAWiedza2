<?php

namespace App\Http\Middleware;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Auth\AdminLogin;
use App\Models\User;
use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RequireAdminTwoFactor extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        $guard = Auth::guard('admin');
        $user = $guard->user();
        $secret = $user instanceof User ? $user->getAppAuthenticationSecret() : null;

        if ($secret === null) {
            return app(Settings::class)->get(SettingKey::AdminTwoFactorRequired)
                ? parent::handle($request, $next)
                : $next($request);
        }

        // Po skonfigurowaniu 2FA trzeba zalogować się ponownie i podać kod.
        if ($request->session()->get(AdminLogin::VERIFIED_SECRET) !== hash('sha256', $secret)) {
            $guard->logoutCurrentDevice();
            $request->session()->regenerate(true);

            return redirect()->guest(route('filament.admin.auth.login'));
        }

        return $next($request);
    }
}
