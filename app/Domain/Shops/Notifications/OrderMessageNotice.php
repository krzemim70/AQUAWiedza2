<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\PushSubscriptions;
use App\Domain\Notifications\Contracts\WebPushNotification;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Order;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Powiadomienie o nowej wiadomości w wątku zamówienia (e-mail i/lub Web Push wg preferencji odbiorcy).
 * Temat i treść nie ujawniają treści wiadomości ani prywatnych danych kontaktowych.
 */
class OrderMessageNotice extends Notification implements ShouldQueueAfterCommit, WebPushNotification
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        #[WithoutRelations] public Order $order,
        public string $recipientSide,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return [];
        }

        $preferences = app(Preferences::class);
        $channels = [];

        if ($preferences->allowsEmail($notifiable->id, Topic::OrderMessages)) {
            $channels[] = 'mail';
        }

        /** @var array<string, mixed> $pushConfig */
        $pushConfig = (array) app(Settings::class)->get(SettingKey::PushNotifications);
        if (
            (bool) ($pushConfig['enabled'] ?? false)
            && app(ResolveAccess::class)->handle($notifiable, Feature::PushNotifications)->allowed
            && $preferences->allowsPush($notifiable->id, Topic::OrderMessages)
            && app(PushSubscriptions::class)->hasAnyFor($notifiable->id)
        ) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        if ($notifiable->isSuspended() || ! $this->order->contactVisible()) {
            return false;
        }

        $authorized = $this->recipientSide === 'shop'
            ? $this->order->shop->members()->where('user_id', $notifiable->id)->exists()
            : $this->order->user_id === $notifiable->id;

        if (! $authorized) {
            return false;
        }

        $preferences = app(Preferences::class);

        if ($channel === 'mail') {
            return $preferences->allowsEmail($notifiable->id, Topic::OrderMessages);
        }

        if ($channel === WebPushChannel::class) {
            return $preferences->allowsPush($notifiable->id, Topic::OrderMessages);
        }

        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;
        $order->loadMissing('shop');
        $mail = new MailMessage;

        if ($this->recipientSide === 'shop') {
            $mail
                ->subject("Nowa wiadomość w zamówieniu #{$order->id}")
                ->line("Klient wysłał nową wiadomość dotyczącą zamówienia #{$order->id} w sklepie {$order->shop->name}.")
                ->line('Otwórz zamówienie w panelu sklepu, aby przeczytać wiadomość i odpowiedzieć.')
                ->action('Otwórz zamówienie w panelu sklepu', route('filament.shop.resources.zamowienia.view', [
                    'tenant' => $order->shop_id,
                    'record' => $order->id,
                ]));

            return NotificationLinks::applyFooter($mail, $notifiable, Topic::OrderMessages);
        }

        $mail
            ->subject("Nowa wiadomość od sklepu w zamówieniu #{$order->id}")
            ->line("Sklep {$order->shop->name} wysłał nową wiadomość dotyczącą Twojego zamówienia #{$order->id}.")
            ->line('Otwórz stronę zamówienia, aby przeczytać wiadomość i odpowiedzieć.')
            ->action('Zobacz zamówienie', route('orders.show', $order->id));

        return NotificationLinks::applyFooter($mail, $notifiable, Topic::OrderMessages);
    }

    public function toWebPush(User $notifiable): ?PushPayload
    {
        $order = $this->order;
        $order->loadMissing('shop');

        if ($this->recipientSide === 'shop') {
            return new PushPayload(
                title: "Nowa wiadomość: zamówienie #{$order->id}",
                body: 'Klient wysłał wiadomość w wątku zamówienia.',
                url: route('filament.shop.resources.zamowienia.view', [
                    'tenant' => $order->shop_id,
                    'record' => $order->id,
                ], false),
                tag: 'order-msg-shop-'.$order->id,
            );
        }

        return new PushPayload(
            title: "Nowa wiadomość: {$order->shop->name}",
            body: "Sklep odpowiedział w zamówieniu #{$order->id}.",
            url: route('orders.show', $order->id, false),
            tag: 'order-msg-customer-'.$order->id,
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Wysyłka powiadomienia o wiadomości w zamówieniu zakończyła się błędem.', [
            'notification' => static::class,
            'notification_id' => $this->id,
            'error_type' => $exception::class,
        ]);
    }
}
