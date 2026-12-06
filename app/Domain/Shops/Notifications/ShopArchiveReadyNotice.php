<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\Shops\Actions\ExportShopArchive;
use App\Domain\Shops\Backoffice\ShopArchiveBuilder;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Policies\ShopArchivePolicy;
use App\Models\User;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\SerializesModels;

/** Powiadomienie e-mail do właściciela sklepu o gotowym archiwum ZIP do pobrania. */
class ShopArchiveReadyNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail, SerializesModels;

    public function __construct(
        #[WithoutRelations] public ShopArchiveExport $archive,
    ) {}

    public function shouldSend(User $notifiable, string $channel): bool
    {
        $this->archive->loadMissing('shop');

        return $this->archive->isDownloadable()
            && app(ShopArchivePolicy::class)->download($notifiable, $this->archive)->allowed();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->archive->loadMissing('shop');
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $expiresLabel = $this->archive->expires_at?->copy()->setTimezone($tz)->format('d.m.Y H:i') ?? 'brak danych';
        $downloadUrl = app(ExportShopArchive::class)->signedDownloadUrl($this->archive)
            ?? route('filament.shop.pages.eksport-danych', ['tenant' => $this->archive->shop_id]);

        return (new MailMessage)
            ->subject("Archiwum danych sklepu {$this->archive->shop->name} jest gotowe do pobrania")
            ->line("Paczka ZIP z danymi sklepu {$this->archive->shop->name} została wygenerowana i czeka na pobranie.")
            ->line("Link do pobrania wygasa {$expiresLabel} ({$tz}), po czym plik zostanie automatycznie usunięty.")
            ->line(ShopArchiveBuilder::DISCLAIMER)
            ->action('Pobierz archiwum ZIP', $downloadUrl);
    }
}
