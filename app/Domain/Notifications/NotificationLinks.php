<?php

namespace App\Domain\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

/** Generuje link zarządzania powiadomieniami i podpisany link jednoklikowego wypisania z kategorii. */
final class NotificationLinks
{
    public static function manageUrl(): string
    {
        return route('account.notifications');
    }

    public static function unsubscribeUrl(int $userId, Topic $topic): string
    {
        return URL::signedRoute('notifications.unsubscribe', [
            'user' => $userId,
            'topic' => $topic->value,
        ]);
    }

    /** @param array<string, mixed> $extra */
    public static function applyFooter(MailMessage $mail, object $notifiable, Topic $topic, array $extra = []): MailMessage
    {
        if (! $notifiable instanceof User || $notifiable->id <= 0 || $topic->isTransactional()) {
            return $extra === [] ? $mail : $mail->markdown('notifications::email', $extra);
        }

        return $mail->markdown('notifications::email', [
            'categoryUnsubscribeUrl' => self::unsubscribeUrl($notifiable->id, $topic),
            'categoryUnsubscribeLabel' => 'Wypisz się: '.$topic->label(),
            ...$extra,
        ]);
    }
}
