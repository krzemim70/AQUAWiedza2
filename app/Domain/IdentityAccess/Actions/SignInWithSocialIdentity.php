<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\SocialIdentity;
use App\Domain\IdentityAccess\Exceptions\SocialSignInFailed;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\IdentityAccess\Models\SocialAccount;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Konto po tożsamości dostawcy: istniejące powiązanie; inaczej powiązanie z kontem o tym samym adresie
 * (tylko gdy dostawca potwierdza adres); inaczej nowe konto bez hasła i bez zgód (użytkownik akceptuje je
 * tak jak po zwykłej rejestracji, przez przepływ zgód).
 */
class SignInWithSocialIdentity
{
    public function handle(SocialIdentity $identity): User
    {
        $existing = $this->find($identity);
        if ($existing !== null) {
            return $existing->user;
        }

        $email = $identity->email !== null ? mb_strtolower(trim($identity->email)) : '';
        if ($email === '' || ! $identity->emailVerified) {
            throw new SocialSignInFailed('Dostawca nie potwierdził adresu e-mail tego konta, więc nie możemy się nim zalogować. Zaloguj się e-mailem i hasłem albo załóż konto zwykłą rejestracją.');
        }

        try {
            return DB::transaction(fn (): User => $this->linkOrCreate($identity, $email));
        } catch (UniqueConstraintViolationException) {
            // Równoległe żądanie zdążyło założyć to samo konto lub powiązanie.
            $account = $this->find($identity) ?? throw new SocialSignInFailed('Nie udało się zalogować. Spróbuj ponownie.');

            return $account->user;
        }
    }

    private function find(SocialIdentity $identity): ?SocialAccount
    {
        return SocialAccount::where('provider', $identity->provider)->where('provider_user_id', $identity->id)->first();
    }

    private function linkOrCreate(SocialIdentity $identity, string $email): User
    {
        $user = User::where('email', $email)->lockForUpdate()->first();
        $created = $user === null;

        if ($user === null) {
            $user = User::create(['name' => $this->nameFor($identity, $email), 'email' => $email, 'password' => null, 'type' => AccountType::Aquarist]);
            $user->markEmailAsVerified();
        } else {
            // Konto może mieć jedno powiązanie na dostawcę; inna tożsamość tego dostawcy oznaczałaby przejęcie.
            if (SocialAccount::where('user_id', $user->id)->where('provider', $identity->provider)->exists()) {
                throw new SocialSignInFailed('To konto jest już powiązane z inną tożsamością tego dostawcy.');
            }

            if (! $user->hasVerifiedEmail()) {
                // Adres potwierdza teraz dostawca; hasło ustawione przez kogoś bez dostępu do skrzynki przestaje działać.
                $user->forceFill(['password' => null, 'remember_token' => Str::random(60)])->markEmailAsVerified();
                app(RevokeAllMobileDevices::class)->handle($user, reason: 'social_link');
            }
        }

        SocialAccount::create(['user_id' => $user->id, 'provider' => $identity->provider, 'provider_user_id' => $identity->id, 'email' => $email]);

        activity('identity')->performedOn($user)->causedBy($user)
            ->event($created ? 'social_created' : 'social_linked')
            ->withProperties(['provider' => $identity->provider])
            ->log($created ? 'Utworzono konto przez dostawcę logowania.' : 'Powiązano konto z dostawcą logowania.');

        if ($created) {
            DB::afterCommit(fn () => event(new Registered($user)));
        }

        return $user;
    }

    private function nameFor(SocialIdentity $identity, string $email): string
    {
        $name = trim((string) $identity->name);

        return mb_substr($name !== '' ? $name : Str::before($email, '@'), 0, 255);
    }
}
