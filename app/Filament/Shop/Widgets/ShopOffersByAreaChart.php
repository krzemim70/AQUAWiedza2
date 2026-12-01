<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Support;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;

/** Wykres kołowy opublikowanych ofert bieżącego sklepu z podziałem na obszary katalogu. */
class ShopOffersByAreaChart extends ChartWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 3;

    protected ?string $heading = 'Opublikowane oferty wg obszarów';

    protected ?string $maxHeight = '280px';

    public static function canView(): bool
    {
        return Filament::getTenant() instanceof Shop;
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $shop = Support::shop();
        $counts = Offer::query()
            ->where('shop_id', $shop->id)
            ->live()
            ->toBase()
            ->selectRaw('area, COUNT(*) as aggregate')
            ->groupBy('area')
            ->pluck('aggregate', 'area')
            ->all();

        $labels = [];
        $values = [];
        foreach (Area::cases() as $area) {
            $labels[] = $area->label();
            $values[] = (int) ($counts[$area->value] ?? 0);
        }

        return [
            'labels' => $labels,
            'datasets' => [
                [
                    'label' => 'Oferty',
                    'data' => $values,
                    'backgroundColor' => ['#0284c7', '#10b981', '#176b68', '#f59e0b', '#8b5cf6'],
                ],
            ],
        ];
    }
}
