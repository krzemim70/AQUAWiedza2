<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Exceptions\SocialSignInFailed;
use App\Domain\IdentityAccess\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class UnlinkSocialAccount
{
    public function handle(User $user, string $provider): void
    {
        DB::transaction(function () use ($user, $provider): void {
            $links = SocialAccount::where('user_id', $user->id)->lockForUpdate()->get();
            $link = $links->firstWhere('provider', $provider);
            if ($link === null) {
                return;
            }

            if ($user->password === null && $links->count() === 1) {
                throw new SocialSignInFailed('To jedyny sposób logowania na tym koncie. Najpierw ustaw hasło: wyloguj się i użyj „Nie pamiętam hasła”.');
            }

            $link->delete();
            activity('identity')->performedOn($user)->causedBy($user)->event('social_unlinked')
                ->withProperties(['provider' => $provider])->log('Odłączono dostawcę logowania.');
        });
    }
}
