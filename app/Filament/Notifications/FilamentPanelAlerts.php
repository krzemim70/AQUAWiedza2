<?php

namespace App\Filament\Notifications;

use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as NotificationFacade;

/** Adapter wysyłający powiadomienia Filamenta do bazy danych dopiero po zatwierdzeniu transakcji. */
final class FilamentPanelAlerts implements PanelAlerts
{
    public function shopApplicationSubmitted(int $applicationId, string $companyName): void
    {
        $notification = Notification::make()
            ->title('Nowe zgłoszenie sklepu do weryfikacji')
            ->body("Zgłoszenie nr {$applicationId} ({$companyName}) czeka na decyzję.")
            ->icon(Heroicon::OutlinedBuildingStorefront)
            ->iconColor('warning')
            ->actions([
                Action::make('open')
                    ->label('Zobacz zgłoszenia')
                    ->url(route('filament.admin.resources.zgloszenia-sklepow.index')),
            ]);

        $this->sendAfterCommit($this->activeAdmins(...), $notification);
    }

    public function recordSpecsDisabledAfterBatch(int $batchId, int $disabledCount): void
    {
        $body = $disabledCount === 1
            ? "Aktywacja partii katalogu #{$batchId} wyłączyła 1 zweryfikowaną specyfikację bez aktualnego cytatu w opisie."
            : "Aktywacja partii katalogu #{$batchId} wyłączyła {$disabledCount} zweryfikowanych specyfikacji bez aktualnego cytatu w opisie.";

        $notification = Notification::make()
            ->title($disabledCount === 1 ? 'Wyłączono zweryfikowaną specyfikację' : 'Wyłączono zweryfikowane specyfikacje')
            ->body($body)
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->iconColor('danger')
            ->actions([
                Action::make('open')
                    ->label('Sprawdź specyfikacje')
                    ->url(route('filament.admin.resources.specyfikacje.index')),
            ]);

        $this->sendAfterCommit($this->activeAdmins(...), $notification);
    }

    public function orderSubmitted(int $shopId, int $orderId): void
    {
        $notification = Notification::make()
            ->title('Nowe zamówienie do rozpatrzenia')
            ->body("Zamówienie nr {$orderId} czeka na decyzję sklepu.")
            ->icon(Heroicon::OutlinedShoppingBag)
            ->iconColor('warning')
            ->actions([
                Action::make('open')
                    ->label('Rozpatrz zamówienie')
                    ->url(route('filament.shop.resources.zamowienia.view', ['tenant' => $shopId, 'record' => $orderId])),
            ]);

        $this->sendAfterCommit(fn (): Collection => $this->shopMembers($shopId), $notification);
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function offerImportFinished(int $shopId, int $batchId, string $state, array $counts): void
    {
        $added = $counts['added'] ?? 0;
        $updated = $counts['updated'] ?? 0;
        $unchanged = $counts['unchanged'] ?? 0;
        $errors = $counts['errors'] ?? 0;
        $failed = $state === 'failed';

        $notification = Notification::make()
            ->title($failed ? 'Import CSV ofert nie powiódł się' : 'Zakończono import CSV ofert')
            ->body("Dodane: {$added}, zaktualizowane: {$updated}, bez zmian: {$unchanged}, błędy: {$errors}.")
            ->icon($failed ? Heroicon::OutlinedExclamationTriangle : ($errors > 0 ? Heroicon::OutlinedExclamationCircle : Heroicon::OutlinedCheckCircle))
            ->iconColor($failed ? 'danger' : ($errors > 0 ? 'warning' : 'success'))
            ->actions([
                Action::make('open')
                    ->label('Otwórz raport importu')
                    ->url(route('filament.shop.pages.import-ofert', ['tenant' => $shopId, 'import' => $batchId])),
            ]);

        $this->sendAfterCommit(fn (): Collection => $this->shopMembers($shopId), $notification);
    }

    public function shopPhotoApproved(int $shopId, int $photoId, string $recordLabel): void
    {
        $notification = Notification::make()
            ->title('Zdjęcie do katalogu zostało zatwierdzone')
            ->body("Zdjęcie #{$photoId} dla pozycji „{$recordLabel}” zostało zatwierdzone przez redakcję.")
            ->icon(Heroicon::OutlinedCheckCircle)
            ->iconColor('success')
            ->actions([
                Action::make('open')
                    ->label('Zobacz zdjęcia')
                    ->url(route('filament.shop.pages.zdjecia-katalogu', ['tenant' => $shopId])),
            ]);

        $this->sendAfterCommit(fn (): Collection => $this->shopMembers($shopId), $notification);
    }

    public function shopPhotoRejected(int $shopId, int $photoId, string $recordLabel, string $reason): void
    {
        $notification = Notification::make()
            ->title('Zdjęcie do katalogu zostało usunięte')
            ->body("Zdjęcie #{$photoId} dla pozycji „{$recordLabel}” zostało usunięte. Powód: {$reason}")
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->iconColor('danger')
            ->actions([
                Action::make('open')
                    ->label('Zobacz zdjęcia')
                    ->url(route('filament.shop.pages.zdjecia-katalogu', ['tenant' => $shopId])),
            ]);

        $this->sendAfterCommit(fn (): Collection => $this->shopMembers($shopId), $notification);
    }

    public function shopArchiveReady(int $shopId, int $archiveId, string $downloadUrl): void
    {
        $notification = Notification::make()
            ->title('Archiwum danych sklepu (ZIP) jest gotowe')
            ->body("Paczka danych #{$archiveId} została wygenerowana i czeka na pobranie.")
            ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
            ->iconColor('success')
            ->actions([
                Action::make('download')
                    ->label('Pobierz archiwum ZIP')
                    ->url($downloadUrl),
                Action::make('open')
                    ->label('Eksport danych')
                    ->url(route('filament.shop.pages.eksport-danych', ['tenant' => $shopId])),
            ]);

        $this->sendAfterCommit(fn (): Collection => $this->shopOwners($shopId), $notification);
    }

    /**
     * @param  Closure(): Collection<int, User>  $resolveRecipients
     */
    private function sendAfterCommit(Closure $resolveRecipients, Notification $notification): void
    {
        $databaseNotification = $notification->toDatabase();

        DB::afterCommit(static function () use ($resolveRecipients, $databaseNotification): void {
            $recipients = $resolveRecipients();

            if ($recipients->isEmpty()) {
                return;
            }

            NotificationFacade::sendNow($recipients, $databaseNotification);
        });
    }

    /**
     * @return Collection<int, User>
     */
    private function activeAdmins(): Collection
    {
        return User::query()
            ->where('is_admin', true)
            ->whereNull('suspended_at')
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    private function shopMembers(int $shopId): Collection
    {
        return User::query()
            ->whereNull('suspended_at')
            ->whereHas('shops', static fn ($query) => $query->whereKey($shopId))
            ->get();
    }

    /**
     * @return Collection<int, User>
     */
    private function shopOwners(int $shopId): Collection
    {
        $ownerIds = Member::query()
            ->where('shop_id', $shopId)
            ->where('role', MemberRole::Owner->value)
            ->pluck('user_id');

        if ($ownerIds->isEmpty()) {
            return new Collection;
        }

        return User::query()
            ->whereNull('suspended_at')
            ->whereIn('id', $ownerIds)
            ->get();
    }
}
