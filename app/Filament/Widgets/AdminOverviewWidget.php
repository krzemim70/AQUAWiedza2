<?php

namespace App\Filament\Widgets;

use App\Domain\Admin\Actions\BuildOperatorSummary;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Photos\PhotoResource;
use App\Filament\Resources\ShopApplications\ShopApplicationResource;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

/** Rząd 1 pulpitu `/admin`: 5 kart stanu i spraw wymagających uwagi operatora. */
class AdminOverviewWidget extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return Gate::allows('manage-settings');
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $days = (int) ($this->pageFilters['days'] ?? 30);
        $summary = app(BuildOperatorSummary::class)->handle(Support::user(), $days);

        $ordersTotal = number_format($summary->periodOrdersTotalGrosze / 100, 2, ',', ' ').' zł';
        $editorialPending = $summary->pendingEditorialItems();
        $batchDescription = $summary->activeBatchId !== null
            ? 'Partia #'.$summary->activeBatchId
                .($summary->activeBatchAt !== null ? ' ('.$summary->activeBatchAt->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i').')' : '')
                .' · zdjęcia: '.$summary->unverifiedPhotos.', spec.: '.($summary->draftSpecs + $summary->disabledSpecs)
            : 'Brak aktywnej partii · zdjęcia: '.$summary->unverifiedPhotos.', spec.: '.($summary->draftSpecs + $summary->disabledSpecs);

        return [
            Stat::make('Zgłoszenia sklepów', (string) $summary->pendingShopApplications)
                ->description('Aktywnych sklepów: '.$summary->activeShops)
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color($summary->pendingShopApplications > 0 ? 'warning' : 'success')
                ->url(ShopApplicationResource::getUrl('index')),

            Stat::make("Zamówienia sklepów ({$summary->days} dni)", $summary->periodOrdersCount.' ('.$ordersTotal.')')
                ->description('W stanie „Nowe”: '.$summary->newOrdersCount)
                ->icon(Heroicon::OutlinedShoppingBag)
                ->color($summary->newOrdersCount > 0 ? 'warning' : 'primary')
                ->chart(array_map('floatval', array_values($summary->dailyOrdersCreated)))
                ->url(OrderResource::getUrl('index')),

            Stat::make('Baza wiedzy i redakcja', (string) $editorialPending)
                ->description($batchDescription)
                ->icon(Heroicon::OutlinedPhoto)
                ->color($summary->disabledSpecs > 0 ? 'danger' : ($editorialPending > 0 ? 'warning' : 'success'))
                ->url(PhotoResource::getUrl('index').'?filters[verified][value]=0'),

            Stat::make('Konta użytkowników', (string) $summary->activeAccounts)
                ->description('Tank: '.$summary->tankAccounts.' · Fishroom: '.$summary->fishroomAccounts)
                ->icon(Heroicon::OutlinedUsers)
                ->color('info')
                ->chart(array_map('floatval', array_values($summary->dailyRegistrations)))
                ->url(UserResource::getUrl('index')),

            Stat::make('Kolejka i błędy w tle', (string) $summary->failedJobs)
                ->description('Oczekujących zadań: '.$summary->pendingJobs)
                ->icon($summary->failedJobs > 0 ? Heroicon::OutlinedExclamationTriangle : Heroicon::OutlinedCheckCircle)
                ->color($summary->failedJobs > 0 ? 'danger' : 'success')
                ->url('#failed-jobs'),
        ];
    }
}
