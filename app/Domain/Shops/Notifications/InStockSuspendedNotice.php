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
 * Powiadomienie dla właściciela sklepu o zawieszeniu statusu ofert „Na stanie” po przekroczeniu progu anulowań (P2B).
 */
class InStockSuspendedNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail, SerializesModels;

    public function __construct(
        #[WithoutRelations] public Shop $shop,
        public string $reason,
        public int $cancelledCount,
        public int $paidCount,
        public int $windowDays,
        public int $maxBps,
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
        $maxPct = number_format($this->maxBps / 100, 1, ',', ' ');
        $panelUrl = route('filament.shop.resources.zamowienia.index', ['tenant' => $this->shop->id]);

        return (new MailMessage)
            ->subject("Zawieszono status ofert „Na stanie” — {$this->shop->name}")
            ->line("Status ofert „Na stanie” dla sklepu {$this->shop->name} został czasowo zawieszony po przekroczeniu dopuszczalnego progu anulowań.")
            ->line("Uzasadnienie: {$this->reason}")
            ->line("Okno oceny: {$this->windowDays} dni · anulowania: {$this->cancelledCount} z {$this->paidCount} opłaconych zamówień „Na stanie” (próg: {$maxPct}%).")
            ->line('Wszystkie aktywne oferty sklepu pozostają widoczne w serwisie jako „Do potwierdzenia” — klienci nadal mogą składać rezerwacje wymagające potwierdzenia sklepu.')
            ->line('Zgodnie z Regulaminem dla Sklepów (rozporządzenie P2B) możesz złożyć wyjaśnienie i wnieść o ręczny przegląd operatora w celu przywrócenia statusu „Na stanie”. [Treść klauzuli odwoławczej do weryfikacji prawnika]')
            ->action('Przejdź do panelu sklepu', $panelUrl);
    }
}
