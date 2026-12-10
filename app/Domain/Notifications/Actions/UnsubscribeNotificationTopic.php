<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\IdentityAccess\Contracts\Accounts;
use App\Domain\Notifications\Topic;

/** Jednoklikowe wypisanie z kategorii e-mail przez podpisany link ze stopki wiadomości. */
class UnsubscribeNotificationTopic
{
    public function __construct(
        private Accounts $accounts,
        private SaveNotificationPreference $savePreference,
    ) {}

    public function handle(int $userId, Topic $topic, ?string $ip = null): bool
    {
        if ($topic->isTransactional()) {
            return false;
        }

        $user = $this->accounts->forIds([$userId])->get($userId);
        if ($user === null) {
            return false;
        }

        $this->savePreference->handle($user, $topic, email: false, ip: $ip);

        return true;
    }
}
