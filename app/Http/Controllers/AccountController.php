<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ChangePassword;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Domain\IdentityAccess\Actions\ListMobileDevices;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Actions\RevokeAllMobileDevices;
use App\Domain\IdentityAccess\Actions\RevokeMobileDevice;
use App\Domain\IdentityAccess\Actions\UnlinkSocialAccount;
use App\Domain\IdentityAccess\Actions\UpdateAccountProfile;
use App\Domain\IdentityAccess\Data\UpdateAccountProfileData;
use App\Domain\IdentityAccess\Exceptions\SocialSignInFailed;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Models\SocialAccount;
use App\Domain\Notifications\Actions\GetNotificationSettings;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\PushSubscriptions;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\CityShopAlerts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Strona „Moje konto”: dane konta, poziom dostępu, sklepy; zmiana nazwy i hasła. */
class AccountController
{
    public function show(
        Request $request,
        ResolveAccess $access,
        Settings $settings,
        Preferences $preferences,
        PushSubscriptions $pushSubscriptions,
        ListMobileDevices $mobileDevices,
        CityShopAlerts $cityShopAlerts,
        GetNotificationSettings $notificationSettings,
        GetProTrialStatus $proTrial,
    ): View {
        $user = $request->user();
        $pushSettings = (array) $settings->get(SettingKey::PushNotifications);

        return view('account', [
            'user' => $user,
            'tier' => $user->tier(),
            'shops' => $user->shops,
            'canWatch' => $access->handle($user, Feature::RecordWatch)->allowed,
            'canPush' => $access->handle($user, Feature::PushNotifications)->allowed,
            'pushGlobalEnabled' => (bool) ($pushSettings['enabled'] ?? false),
            'pushEnabled' => $preferences->allowsPush($user->id, Topic::Reminders),
            'pushSubscriptionCount' => $pushSubscriptions->countFor($user->id),
            'vapidPublicKey' => trim((string) config('services.webpush.public_key', '')),
            'orderMessagesEmailEnabled' => $preferences->allowsEmail($user->id, Topic::OrderMessages),
            'orderMessagesPushEnabled' => $preferences->allowsPush($user->id, Topic::OrderMessages),
            'serviceRequestsEmailEnabled' => $preferences->allowsEmail($user->id, Topic::ServiceRequests),
            'serviceRequestsPushEnabled' => $preferences->allowsPush($user->id, Topic::ServiceRequests),
            'mobileDevices' => $mobileDevices->handle($user),
            'cityShopAlerts' => $cityShopAlerts->forUser($user->id),
            'notificationSettings' => $notificationSettings->handle($user),
            'canManageNotifications' => Gate::forUser($user)->allows('update', [NotificationUserSetting::class, $user]),
            'proTrial' => $proTrial->handle($user),
            'socialAccounts' => SocialAccount::where('user_id', $user->id)->pluck('provider')->all(),
        ]);
    }

    public function unlinkSocial(Request $request, string $provider, UnlinkSocialAccount $unlink): RedirectResponse
    {
        try {
            $unlink->handle($request->user(), $provider);
        } catch (SocialSignInFailed $e) {
            return back()->withErrors(['social' => $e->getMessage()]);
        }

        return back()->with('status', 'Odłączono dostawcę logowania.');
    }

    public function updateName(Request $request, UpdateAccountProfile $updateProfile): RedirectResponse
    {
        /** @var array{name: string} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $updateProfile->handle($request->user(), new UpdateAccountProfileData(hasName: true, name: $data['name']));

        return back()->with('status', 'Zapisano nazwę.');
    }

    /** Miasto jest opcjonalne: puste pole czyści wartość. */
    public function updateCity(Request $request, UpdateAccountProfile $updateProfile, ResolveAccess $access): RedirectResponse
    {
        $decision = $access->handle($request->user(), Feature::OwnData);
        if (! $decision->allowed) {
            throw new AuthorizationException($decision->message);
        }

        /** @var array{city?: string|null} $data */
        $data = $request->validate(['city' => ['nullable', 'string', 'max:100']]);
        $updateProfile->handle($request->user(), new UpdateAccountProfileData(hasCity: true, city: $data['city'] ?? null));

        return back()->with('status', 'Zapisano miasto.');
    }

    public function revokeDevice(Request $request, int $tokenId, RevokeMobileDevice $revoke): RedirectResponse
    {
        abort_unless($revoke->handle($request->user(), $tokenId), 404);

        return back()->with('status', 'Wylogowano wybrane urządzenie.');
    }

    public function revokeAllDevices(Request $request, RevokeAllMobileDevices $revokeAll): RedirectResponse
    {
        $revokeAll->handle($request->user());

        return back()->with('status', 'Wylogowano wszystkie urządzenia mobilne.');
    }

    public function updatePassword(Request $request, Settings $settings, ChangePassword $changePassword): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min((int) $settings->get(SettingKey::PasswordMinLength))],
        ]);
        $changePassword->handle($request->user(), $data['password']);
        $request->session()->regenerate(true);

        return back()->with('status', 'Zmieniono hasło.');
    }
}
