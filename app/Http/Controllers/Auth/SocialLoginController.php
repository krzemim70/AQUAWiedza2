<?php

namespace App\Http\Controllers\Auth;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Actions\SignInWithSocialIdentity;
use App\Domain\IdentityAccess\Data\SocialIdentity;
use App\Domain\IdentityAccess\Exceptions\SocialSignInFailed;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\SocialProviders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\AbstractUser;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use SocialiteProviders\Apple\Provider as AppleProvider;
use Throwable;

/** Logowanie przez Google i Apple (przekierowanie i powrót); wyłączony dostawca to 404. */
class SocialLoginController
{
    public function redirect(string $provider, SocialProviders $providers): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        abort_unless($providers->enabled($provider), 404);

        return $this->driver($provider)->redirect();
    }

    public function callback(
        Request $request,
        string $provider,
        SocialProviders $providers,
        SignInWithSocialIdentity $signIn,
        ResolveAccess $access,
        AcceptConsents $consents,
    ): RedirectResponse {
        abort_unless($providers->enabled($provider), 404);

        try {
            $remote = $this->driver($provider)->user();
            $raw = $remote instanceof AbstractUser ? $remote->getRaw() : [];
            $identity = new SocialIdentity(
                $provider,
                (string) $remote->getId(),
                $remote->getEmail(),
                filter_var($raw['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
                $remote->getName(),
            );
            $user = $signIn->handle($identity);
        } catch (SocialSignInFailed $e) {
            return redirect()->route('login')->withErrors(['email' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('login')->withErrors(['email' => 'Nie udało się zalogować przez dostawcę. Spróbuj ponownie.']);
        }

        $decision = $access->handle($user, Feature::Login);
        if (! $decision->allowed) {
            return redirect()->route('login')->withErrors(['email' => $decision->message]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        return $consents->current($user) ? redirect()->intended($user->homePath()) : redirect()->guest(route('consents'));
    }

    private function driver(string $provider): Provider
    {
        $driver = Socialite::driver($provider);

        // Apple wraca metodą POST z innej domeny, więc bez sesji: nonce niesie zaszyfrowane ciasteczko.
        return $driver instanceof AppleProvider ? $driver->stateless()->cookieNonce() : $driver;
    }
}
