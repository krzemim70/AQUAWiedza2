<?php

namespace App\Domain\IdentityAccess\Models;

enum AccessChangeKind: string
{
    case Activated = 'activated';
    case FishroomGranted = 'fishroom_granted';
    case FishroomRevoked = 'fishroom_revoked';
    case FishroomExpired = 'fishroom_expired';
    case FishroomTrialStarted = 'fishroom_trial_started';
    case FishroomTrialCancelled = 'fishroom_trial_cancelled';
    case Suspended = 'suspended';
    case Unsuspended = 'unsuspended';
    case Imported = 'imported';

    public function label(): string
    {
        return match ($this) {
            self::Activated => 'Aktywowano konto',
            self::FishroomGranted => 'Nadano Fishroom',
            self::FishroomRevoked => 'Przywrócono Tank',
            self::FishroomExpired => 'Fishroom wygasł (Tank)',
            self::FishroomTrialStarted => 'Rozpoczęto okres próbny Pro',
            self::FishroomTrialCancelled => 'Zrezygnowano z okresu próbnego Pro',
            self::Suspended => 'Zawieszono konto',
            self::Unsuspended => 'Odwieszono konto',
            self::Imported => 'Import z WordPressa',
        };
    }
}
