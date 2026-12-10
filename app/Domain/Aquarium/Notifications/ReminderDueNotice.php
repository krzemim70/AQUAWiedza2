<?php

namespace App\Domain\Aquarium\Notifications;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\WebPushNotification;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\ExpoPushChannel;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReminderDueNotice extends Notification implements ShouldQueueAfterCommit, WebPushNotification
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<array{tank_id: int, tank_name: string, title: string}>  $items
     */
    public function __construct(public array $items) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User || $notifiable->isSuspended()) {
            return [];
        }

        $preferences = app(Preferences::class);
        $channels = [];

        if ($preferences->allowsEmail($notifiable->id, Topic::Reminders)) {
            $channels[] = 'mail';
        }

        if ($preferences->allowsPush($notifiable->id, Topic::Reminders)) {
            $settings = app(Settings::class);
            $webConfig = (array) $settings->get(SettingKey::PushNotifications);
            if ((bool) ($webConfig['enabled'] ?? false)) {
                $channels[] = WebPushChannel::class;
            }

            $mobileConfig = (array) $settings->get(SettingKey::MobilePush);
            if ((bool) ($mobileConfig['enabled'] ?? false)) {
                $channels[] = ExpoPushChannel::class;
            }
        }

        return $channels;
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        if ($notifiable->isSuspended() || $this->items === []) {
            return false;
        }

        $access = app(ResolveAccess::class);
        if (! $access->handle($notifiable, Feature::Reminders)->allowed) {
            return false;
        }

        if ($channel === 'mail') {
            return app(Preferences::class)->allowsEmail($notifiable->id, Topic::Reminders);
        }

        if ($channel === WebPushChannel::class) {
            $config = (array) app(Settings::class)->get(SettingKey::PushNotifications);
            if (! (bool) ($config['enabled'] ?? false)) {
                return false;
            }

            return $access->handle($notifiable, Feature::PushNotifications)->allowed
                && app(Preferences::class)->allowsPush($notifiable->id, Topic::Reminders);
        }

        if ($channel === ExpoPushChannel::class) {
            $config = (array) app(Settings::class)->get(SettingKey::MobilePush);
            if (! (bool) ($config['enabled'] ?? false)) {
                return false;
            }

            return $access->handle($notifiable, Feature::PushNotifications)->allowed
                && app(Preferences::class)->allowsPush($notifiable->id, Topic::Reminders);
        }

        return false;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->items);
        $mail = new MailMessage;

        if ($count === 1) {
            $item = $this->items[0];
            $mail
                ->subject('Przypomnienie na dziś: '.$item['tank_name'])
                ->greeting('Przypomnienie w akwarium '.$item['tank_name'])
                ->line('Na dziś masz zaplanowane zadanie: '.$item['title'].'.')
                ->action('Otwórz przypomnienia zbiornika', route('aquarium.tank', ['tank' => $item['tank_id'], 'karta' => 'przypomnienia']));
        } else {
            $mail
                ->subject("Przypomnienia na dziś ({$count})")
                ->greeting("Masz {$count} przypomnienia na dziś");

            foreach ($this->items as $item) {
                $mail->line($item['tank_name'].': '.$item['title']);
            }

            $mail->action('Otwórz Moje akwarium', route('aquarium.index'));
        }

        return NotificationLinks::applyFooter($mail, $notifiable, Topic::Reminders);
    }

    public function toWebPush(User $notifiable): ?PushPayload
    {
        if ($this->items === []) {
            return null;
        }

        if (count($this->items) === 1) {
            $item = $this->items[0];

            return new PushPayload(
                title: 'Przypomnienie: '.$item['tank_name'],
                body: $item['title'],
                url: route('aquarium.tank', ['tank' => $item['tank_id'], 'karta' => 'przypomnienia'], false),
                tag: 'reminder-'.$item['tank_id'],
            );
        }

        $count = count($this->items);
        $summary = implode(', ', array_map(
            fn (array $item): string => $item['tank_name'].': '.$item['title'],
            array_slice($this->items, 0, 3),
        ));
        if ($count > 3) {
            $summary .= '…';
        }

        return new PushPayload(
            title: 'Przypomnienia na dziś ('.$count.')',
            body: $summary,
            url: route('aquarium.index', [], false),
            tag: 'reminders-today',
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Wysyłka powiadomienia o przypomnieniu zakończyła się błędem.', [
            'notification' => static::class,
            'notification_id' => $this->id,
            'error_type' => $exception::class,
        ]);
    }
}
