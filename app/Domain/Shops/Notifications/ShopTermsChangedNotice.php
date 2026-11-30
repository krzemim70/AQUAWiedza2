<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\Shops\Models\ShopTermsVersion;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Powiadomienie P2B o nowej wersji Regulaminu dla Sklepów. */
class ShopTermsChangedNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail;

    public function __construct(public ShopTermsVersion $version) {}

    public function toMail(object $notifiable): MailMessage
    {
        $effectiveDate = $this->version->effective_from
            ->copy()
            ->timezone((string) config('app.display_timezone'))
            ->format('d.m.Y H:i');

        return (new MailMessage)
            ->subject('Zmiana Regulaminu dla Sklepów — wejście w życie '.$effectiveDate)
            ->line("Opublikowano nową wersję Regulaminu dla Sklepów ({$this->version->version}).")
            ->line("Data wejścia w życie: {$effectiveDate}.")
            ->line('Podsumowanie zmian: '.$this->version->summary)
            ->line('Masz prawo wypowiedzieć umowę przed datą wejścia zmian w życie.')
            ->action('Zobacz nową wersję regulaminu', route('shops.terms.show', ['wersja' => $this->version->version]));
    }
}
