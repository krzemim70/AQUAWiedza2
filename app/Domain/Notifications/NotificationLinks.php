<?php

namespace App\Domain\Notifications;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\URL;

/** Generuje link zarządzania powiadomieniami i podpisany, wygasający link wypisania (GET pokazuje potwierdzenie, wypisanie wykonuje POST) z kategorii. */
final class NotificationLinks
{
    public static function manageUrl(): string
    {
        return route('account.notifications');
    }

    public static function unsubscribeUrl(int $userId, Topic $topic): string
    {
        $policy = (array) app(Settings::class)->get(SettingKey::NotificationPolicy);
        $days = max(1, (int) ($policy['unsubscribe_link_days'] ?? 60));

        return URL::temporarySignedRoute('notifications.unsubscribe', now()->addDays($days), [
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
