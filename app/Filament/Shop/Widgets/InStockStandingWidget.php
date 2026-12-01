<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Actions\EvaluateShopInStockStanding;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Support;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Widżet wskaźnika anulowań zamówień „Na stanie” oraz statusu zawieszenia dla bieżącego sklepu. */
class InStockStandingWidget extends StatsOverviewWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return Filament::getTenant() instanceof Shop;
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $shop = Support::shop();
        $standing = app(EvaluateShopInStockStanding::class)->inspect($shop);
        $kycVerified = app(MerchantVerification::class)->verifiedByShopIds([$shop->id])[$shop->id] ?? false;

        $rateLabel = number_format($standing->ratePercent, 1, ',', ' ').'%';
        $maxLabel = number_format($standing->maxBps / 100, 1, ',', ' ').'%';

        $standingDescription = $standing->suspended
            ? ($standing->suspensionReason ?? 'Status „Na stanie” zawieszony do ręcznego przeglądu operatora.')
            : 'Oferty z magazynu lub świeżej integracji API mogą mieć status „Na stanie”.';

        $rateColor = $standing->suspended || $standing->exceedsThreshold
            ? 'danger'
            : ($standing->cancelledInStockCount > 0 ? 'warning' : 'success');

        return [
            Stat::make('Status ofert „Na stanie”', $standing->suspended ? 'Zawieszony' : 'Aktywny')
                ->description($standingDescription)
                ->icon($standing->suspended ? Heroicon::OutlinedExclamationTriangle : Heroicon::OutlinedCheckCircle)
                ->color($standing->suspended ? 'danger' : 'success'),

            Stat::make("Wskaźnik anulowań ({$standing->windowDays} dni)", $rateLabel)
                ->description("{$standing->cancelledInStockCount} z {$standing->paidInStockCount} opłaconych zamówień „Na stanie” · próg: {$maxLabel} (od {$standing->minOrders} zamówień)")
                ->icon(Heroicon::OutlinedChartBar)
                ->color($rateColor),

            Stat::make('Płatności online (KYC)', $kycVerified ? 'Zweryfikowane' : 'Brak weryfikacji')
                ->description($kycVerified ? 'Sklep spełnia wymóg płatności online dla ofert „Na stanie”.' : 'Wymagane zweryfikowane konto submerchanta u operatora płatności.')
                ->icon($kycVerified ? Heroicon::OutlinedShieldCheck : Heroicon::OutlinedClock)
                ->color($kycVerified ? 'success' : 'warning'),
        ];
    }
}
