<?php

namespace App\Domain\Notifications;

use App\Domain\Notifications\Contracts\Preferences;
use App\Models\User;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Notification;

abstract class PreferenceMail extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail;

    private ?int $queueRecipient = null;

    abstract protected function topic(): Topic;

    /** Wywołać po zatwierdzeniu transakcji. Przechodzi przez bramę preferencji, ciszy nocnej i limitu dziennego. */
    public function queueFor(User $user): bool
    {
        $this->queueRecipient = $user->id;

        return app(NotificationGate::class)->send($user, $this, $this->topic())->isDispatched();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof User && ($this->queueRecipient === $notifiable->id || $this->allowsEmail($notifiable))
            ? ['mail'] : [];
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $channel === 'mail' && $this->allowsEmail($notifiable);
    }

    private function allowsEmail(User $user): bool
    {
        return app(Preferences::class)->allowsEmail($user->id, $this->topic());
    }
}
