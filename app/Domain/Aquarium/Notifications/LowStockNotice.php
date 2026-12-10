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

class LowStockNotice extends Notification implements ShouldQueueAfterCommit, WebPushNotification
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<array{
     *     supply_id: int,
     *     tank_id: int,
     *     tank_name: string,
     *     product_name: string,
     *     days_remaining: int,
     *     offers_url: string|null,
     * }>  $items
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

        if ($preferences->allowsEmail($notifiable->id, Topic::LowStock)) {
            $channels[] = 'mail';
        }

        if ($preferences->allowsPush($notifiable->id, Topic::LowStock)) {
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
        if (! $access->handle($notifiable, Feature::TankSupplies)->allowed) {
            return false;
        }

        if ($channel === 'mail') {
            return app(Preferences::class)->allowsEmail($notifiable->id, Topic::LowStock);
        }

        if ($channel === WebPushChannel::class) {
            $config = (array) app(Settings::class)->get(SettingKey::PushNotifications);
            if (! (bool) ($config['enabled'] ?? false)) {
                return false;
            }

            return $access->handle($notifiable, Feature::PushNotifications)->allowed
                && app(Preferences::class)->allowsPush($notifiable->id, Topic::LowStock);
        }

        if ($channel === ExpoPushChannel::class) {
            $config = (array) app(Settings::class)->get(SettingKey::MobilePush);
            if (! (bool) ($config['enabled'] ?? false)) {
                return false;
            }

            return $access->handle($notifiable, Feature::PushNotifications)->allowed
                && app(Preferences::class)->allowsPush($notifiable->id, Topic::LowStock);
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
                ->subject('Kończy się zapas: '.$item['product_name'])
                ->greeting('Szacowany niski stan zapasu ('.$item['tank_name'].')')
                ->line('Na podstawie zapisanego przez Ciebie harmonogramu szacujemy, że '.$item['product_name'].' skończy się za około '.$this->daysLabel($item['days_remaining']).'.')
                ->action('Zobacz zapasy zbiornika', route('aquarium.tank', ['tank' => $item['tank_id'], 'karta' => 'zapasy']));
        } else {
            $mail
                ->subject("Kończą się zapasy ({$count})")
                ->greeting("Szacowany niski stan zapasów ({$count})")
                ->line('Na podstawie zapisanych harmonogramów szacujemy, że wkrótce skończą się:');

            foreach ($this->items as $item) {
                $mail->line($item['tank_name'].': '.$item['product_name'].' (za około '.$this->daysLabel($item['days_remaining']).')');
            }

            $tankIds = array_values(array_unique(array_column($this->items, 'tank_id')));
            $url = count($tankIds) === 1
                ? route('aquarium.tank', ['tank' => $tankIds[0], 'karta' => 'zapasy'])
                : route('aquarium.index');

            $mail->action('Otwórz zapasy', $url);
        }

        return NotificationLinks::applyFooter($mail, $notifiable, Topic::LowStock);
    }

    public function toWebPush(User $notifiable): ?PushPayload
    {
        if ($this->items === []) {
            return null;
        }

        if (count($this->items) === 1) {
            $item = $this->items[0];
            $body = 'Szacujemy, że '.$item['product_name'].' skończy się za około '.$this->daysLabel($item['days_remaining']).'.';
            if ($item['offers_url'] !== null) {
                $body .= ' Zobacz oferty: '.$item['offers_url'];
            }

            return new PushPayload(
                title: 'Kończy się zapas: '.$item['tank_name'],
                body: $body,
                url: route('aquarium.tank', ['tank' => $item['tank_id'], 'karta' => 'zapasy'], false),
                tag: 'low-stock-'.$item['supply_id'],
            );
        }

        $count = count($this->items);
        $summary = implode(', ', array_map(
            fn (array $item): string => $item['product_name'].' (za około '.$this->daysLabel($item['days_remaining']).')',
            array_slice($this->items, 0, 3),
        ));
        if ($count > 3) {
            $summary .= '…';
        }

        $tankIds = array_values(array_unique(array_column($this->items, 'tank_id')));
        $url = count($tankIds) === 1
            ? route('aquarium.tank', ['tank' => $tankIds[0], 'karta' => 'zapasy'], false)
            : route('aquarium.index', [], false);

        return new PushPayload(
            title: 'Kończą się zapasy ('.$count.')',
            body: 'Szacujemy, że wkrótce skończą się: '.$summary.'.',
            url: $url,
            tag: 'low-stock-summary',
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Wysyłka powiadomienia o niskim stanie zapasów zakończyła się błędem.', [
            'notification' => static::class,
            'notification_id' => $this->id,
            'error_type' => $exception::class,
        ]);
    }

    private function daysLabel(int $days): string
    {
        return $days === 1 ? '1 dzień' : $days.' dni';
    }
}
