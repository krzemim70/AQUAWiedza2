<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

class ChangePassword
{
    public function __construct(private ?RevokeAllMobileDevices $revokeDevices = null) {}

    public function handle(User $user, #[SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($user, $password): void {
            // Hash w sesji, token „Zapamiętaj mnie” i tokeny urządzeń mobilnych przestają działać.
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            ($this->revokeDevices ?? app(RevokeAllMobileDevices::class))->handle($user, reason: 'password_changed');
        });
    }
}
