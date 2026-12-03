<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\SerializesModels;

/**
 * Powiadomienie dla właściciela sklepu o automatycznym wyłączeniu endpointu webhooków (wyłącznik awaryjny).
 */
class WebhookEndpointDisabledNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail, SerializesModels;

    public function __construct(
        #[WithoutRelations] public Shop $shop,
        public string $endpointUrl,
        public int $consecutiveFailures,
        public string $reason,
    ) {}

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $this->shop->members()
            ->where('user_id', $notifiable->id)
            ->where('role', MemberRole::Owner->value)
            ->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $panelUrl = url("/panel-sklepu/{$this->shop->id}/integracja-api");

        return (new MailMessage)
            ->subject("Wyłączono endpoint webhooków — {$this->shop->name}")
            ->line("Endpoint webhooków sklepu {$this->shop->name} ({$this->endpointUrl}) został automatycznie wyłączony po {$this->consecutiveFailures} kolejnych nieudanych próbach dostarczenia.")
            ->line("Ostatni błąd: {$this->reason}")
            ->line('Po usunięciu awarii po stronie systemu sklepu włącz endpoint ponownie w panelu sklepu i pobierz pominięte zamówienia przez GET /api/v1/shop/orders?updated_since=...')
            ->action('Przejdź do integracji API', $panelUrl);
    }
}
