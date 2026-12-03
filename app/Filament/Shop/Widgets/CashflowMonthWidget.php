<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Actions\BuildCashflowReport;
use App\Filament\Shop\Pages\CashflowReportPage;
use App\Filament\Shop\Support;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Widżet pulpitu sklepu: podsumowanie przychodów, kosztów i wyniku operacyjnego w bieżącym miesiącu. */
class CashflowMonthWidget extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 6;

    public static function canView(): bool
    {
        return Support::canReadBackoffice();
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $shop = Support::shop();
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $now = now()->setTimezone($tz);

        $report = app(BuildCashflowReport::class)->handle(
            actor: Support::user(),
            shop: $shop,
            fromDate: $now->copy()->startOfMonth(),
            toDate: $now->copy()->endOfMonth(),
        );

        $reportUrl = CashflowReportPage::getUrl();

        return [
            Stat::make('Utarg w tym miesiącu', Support::money($report->netSalesGrossGrosze))
                ->description('Zestawienie pomocnicze (nie KPiR) · lada i zamówienia')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->url($reportUrl),

            Stat::make('Koszty stałe i straty RW', Support::money($report->fixedCostsGrossGrosze + $report->stockLossesNetGrosze + $report->platformCommissionGrossGrosze))
                ->description('Nieopłacone zobowiązania: '.Support::money($report->unpaidExpenseGrossGrosze))
                ->icon(Heroicon::OutlinedReceiptPercent)
                ->color($report->unpaidExpenseGrossGrosze > 0 ? 'warning' : 'gray')
                ->url($reportUrl),

            Stat::make('Szacunkowy wynik operacyjny', Support::money($report->operatingResultGrosze))
                ->description('Po uwzględnieniu COGS, strat RW i kosztów stałych')
                ->icon(Heroicon::OutlinedChartBarSquare)
                ->color($report->operatingResultGrosze >= 0 ? 'success' : 'danger')
                ->url($reportUrl),
        ];
    }
}
