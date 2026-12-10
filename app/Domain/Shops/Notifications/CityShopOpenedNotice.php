<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Models\User;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/** Jednorazowe powiadomienie e-mail po aktywacji placówki sklepu w obserwowanym mieście. */
class CityShopOpenedNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail, SerializesModels;

    public function __construct(
        public string $shopName,
        public string $shopSlug,
        public string $city,
    ) {}

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $channel === 'mail'
            && ! $notifiable->isSuspended()
            && app(Preferences::class)->allowsEmail($notifiable->id, Topic::CityShops);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Nowy sklep akwarystyczny w mieście '.$this->city)
            ->greeting('Nowy sklep w Twojej okolicy')
            ->line("W mieście {$this->city} pojawiła się aktywna placówka sklepu {$this->shopName}.")
            ->line('To jednorazowe powiadomienie wysłane na Twoją prośbę. Prośba dla tego miasta została automatycznie usunięta.')
            ->action('Zobacz ofertę sklepu', route('shops.show', $this->shopSlug));

        return NotificationLinks::applyFooter($mail, $notifiable, Topic::CityShops);
    }
}
