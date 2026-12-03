<?php

namespace App\Filament\Shop\Resources\CashflowEntries\Pages;

use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Filament\Shop\Pages\CashflowReportPage;
use App\Filament\Shop\Resources\CashflowEntries\CashflowEntryResource;
use App\Filament\Shop\Support;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListCashflowEntries extends ListRecords
{
    protected static string $resource = CashflowEntryResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $shopId = Support::shop()->id;
        $base = CashflowEntry::query()->where('shop_id', $shopId);

        $total = (clone $base)->count();
        $incomes = (clone $base)->where('direction', CashflowDirection::Income->value)->count();
        $expenses = (clone $base)->where('direction', CashflowDirection::Expense->value)->count();
        $unpaid = (clone $base)->whereNull('paid_at')->count();

        return [
            'all' => Tab::make('Wszystkie')->badge($total),
            'incomes' => Tab::make('Przychody')
                ->badge($incomes)
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('direction', CashflowDirection::Income->value)),
            'expenses' => Tab::make('Rozchody i koszty')
                ->badge($expenses)
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('direction', CashflowDirection::Expense->value)),
            'unpaid' => Tab::make('Nieopłacone')
                ->badge($unpaid)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('paid_at')),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            CashflowEntryResource::manualEntryAction(CashflowDirection::Expense),
            CashflowEntryResource::manualEntryAction(CashflowDirection::Income),
            Action::make('reportPage')
                ->label('Zestawienie i marża')
                ->icon(Heroicon::OutlinedChartBarSquare)
                ->color('gray')
                ->url(fn (): string => CashflowReportPage::getUrl()),
            Action::make('exportCsv')
                ->label('Eksport CSV dla księgowej')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->url(fn (): string => route('shop.backoffice.cashflow-csv', Support::shop())),
        ];
    }
}
