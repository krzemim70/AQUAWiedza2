<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Models\Delivery;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\StockItem;
use App\Filament\Shop\Resources\Deliveries\DeliveryResource;
use App\Filament\Shop\Resources\StockItems\StockItemResource;
use App\Filament\Shop\Support;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Pulpit zaplecza magazynowego: kwarantanna, braki poniżej stanu minimalnego, krótkie daty ważności i faktury hurtowni. */
class BackofficeOverviewWidget extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 2;

    public static function canView(): bool
    {
        return Support::canReadBackoffice();
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $shopId = Support::shop()->id;
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $todayLocal = now()->setTimezone($tz);
        $cutoff30 = $todayLocal->copy()->addDays(30)->toDateString();
        $cutoff7 = $todayLocal->copy()->addDays(7)->toDateString();

        $quarantineQty = (int) StockItem::query()
            ->where('shop_id', $shopId)
            ->sum('quarantine_qty');
        $quarantineItems = StockItem::query()
            ->where('shop_id', $shopId)
            ->where('quarantine_qty', '>', 0)
            ->count();

        $lowStockCount = StockItem::query()
            ->where('shop_id', $shopId)
            ->where('active', true)
            ->where('min_qty', '>', 0)
            ->whereColumn('sellable_qty', '<', 'min_qty')
            ->count();

        $expiringBatches = StockBatch::query()
            ->where('shop_id', $shopId)
            ->where('remaining_sellable_qty', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff30)
            ->count();

        $dueDeliveriesQuery = Delivery::query()
            ->where('shop_id', $shopId)
            ->whereNull('paid_at')
            ->whereNotNull('due_on')
            ->where('due_on', '<=', $cutoff7);
        $dueDeliveriesCount = (clone $dueDeliveriesQuery)->count();
        $dueDeliveriesTotal = (int) (clone $dueDeliveriesQuery)->sum('total_gross_grosze');

        return [
            Stat::make('W kwarantannie', (string) $quarantineQty.' szt.')
                ->description('Pozycji w kwarantannie: '.$quarantineItems)
                ->icon(Heroicon::OutlinedShieldExclamation)
                ->color($quarantineItems > 0 ? 'warning' : 'success')
                ->url(StockItemResource::getUrl('index', ['tab' => 'quarantine'])),

            Stat::make('Braki poniżej minimum', (string) $lowStockCount)
                ->description('Pozycje ze stanem < min_qty')
                ->icon(Heroicon::OutlinedArrowTrendingDown)
                ->color($lowStockCount > 0 ? 'danger' : 'success')
                ->url(StockItemResource::getUrl('index', ['tab' => 'low_stock'])),

            Stat::make('Krótka ważność (≤30 dni)', (string) $expiringBatches)
                ->description('Partie wymagające przeceny lub wycofania')
                ->icon(Heroicon::OutlinedClock)
                ->color($expiringBatches > 0 ? 'warning' : 'success')
                ->url(StockItemResource::getUrl('index')),

            Stat::make('Faktury hurtowni (≤7 dni)', (string) $dueDeliveriesCount)
                ->description($dueDeliveriesCount > 0 ? 'Do zapłaty: '.Support::money($dueDeliveriesTotal) : 'Brak pilnych płatności')
                ->icon(Heroicon::OutlinedBanknotes)
                ->color($dueDeliveriesCount > 0 ? 'danger' : 'success')
                ->url(DeliveryResource::getUrl('index', ['tab' => 'due_soon'])),
        ];
    }
}
