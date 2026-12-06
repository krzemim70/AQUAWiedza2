<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\Shops\Models\DailyReport;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Raport dobowy sklepu: tylko agregaty, bez danych klientów. */
class DailyReportNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail;

    public function __construct(public Shop $shop, public DailyReport $report) {}

    public function shouldSend(User $notifiable, string $channel): bool
    {
        return $this->shop->members()->where('user_id', $notifiable->id)->exists();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->report->data;
        $mail = (new MailMessage)->subject("Raport dobowy: {$this->shop->name}, {$this->report->business_date->format('d.m.Y')}");
        foreach (OrderState::cases() as $state) {
            $count = (int) ($data['orders'][$state->value] ?? 0);
            $mail->line("{$state->label()}: {$count}");
        }

        $mail
            ->line("Sztuki zarezerwowane: {$data['pieces']['reserved']}, zwolnione: {$data['pieces']['released']}, wydane: {$data['pieces']['issued']}")
            ->line('Potwierdzone wpływy: '.number_format($data['payments_grosze'] / 100, 2, ',', ' ').' zł');

        if (isset($data['counter_sales'])) {
            $counterGross = (int) ($data['counter_sales']['gross_grosze'] ?? 0);
            $counterCount = (int) ($data['counter_sales']['count'] ?? 0);
            $mail->line("Sprzedaż z lady: {$counterCount} dok. (".number_format($counterGross / 100, 2, ',', ' ').' zł brutto)');
        }

        if (isset($data['stock_losses'])) {
            $lossQty = (int) ($data['stock_losses']['qty'] ?? 0);
            $lossCost = (int) ($data['stock_losses']['cost_net_grosze'] ?? 0);
            $mail->line("Straty magazynowe RW: {$lossQty} szt. (".number_format($lossCost / 100, 2, ',', ' ').' zł netto)');
        }

        if (isset($data['expiring_batches_count'])) {
            $expiring = (int) $data['expiring_batches_count'];
            $mail->line("Partie z krótką datą ważności (≤30 dni): {$expiring}");
        }

        return $mail
            ->action('Zobacz zamówienia sklepu', route('filament.shop.resources.zamowienia.index', ['tenant' => $this->shop->id]));
    }
}
