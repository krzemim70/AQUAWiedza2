<?php

namespace App\Domain\Aquarium\Notifications;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\WebPushNotification;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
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
        return $notifiable instanceof User ? [WebPushChannel::class] : [];
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        if ($channel !== WebPushChannel::class) {
            return false;
        }

        $config = (array) app(Settings::class)->get(SettingKey::PushNotifications);
        if (! ($config['enabled'] ?? false)) {
            return false;
        }

        $access = app(ResolveAccess::class);

        return $access->handle($notifiable, Feature::PushNotifications)->allowed
            && $access->handle($notifiable, Feature::TankSupplies)->allowed
            && app(Preferences::class)->allowsPush($notifiable->id, Topic::LowStock);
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
        Log::error('Wysyłka powiadomienia push o niskim stanie zapasów zakończyła się błędem.', [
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
