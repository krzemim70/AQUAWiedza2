<?php

namespace App\Filament\Shop\Widgets;

use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Support;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/** Wykres słupkowy dziennej liczby zamówień złożonych i odebranych dla bieżącego sklepu. */
class ShopOrdersChart extends ChartWidget
{
    protected static ?bool $isLazyLoaded = false;

    protected static ?int $sort = 2;

    protected ?string $heading = 'Zamówienia (ostatnie 14 dni)';

    protected ?string $maxHeight = '280px';

    public static function canView(): bool
    {
        return Filament::getTenant() instanceof Shop;
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $shop = Support::shop();
        $days = 14;

        $createdSeries = $this->dailySeries(
            Order::query()->where('shop_id', $shop->id),
            'created_at',
            $days,
        );
        $pickedUpSeries = $this->dailySeries(
            Order::query()->where('shop_id', $shop->id)->where('state', OrderState::PickedUp->value),
            'finished_at',
            $days,
        );

        $labels = array_map(
            static fn (string $date): string => Carbon::parse($date)->format('d.m'),
            array_keys($createdSeries),
        );

        return [
            'labels' => $labels,
            'datasets' => [
                [
                    'label' => 'Złożone',
                    'data' => array_values($createdSeries),
                    'backgroundColor' => '#176b68',
                    'borderColor' => '#176b68',
                ],
                [
                    'label' => 'Odebrane',
                    'data' => array_values($pickedUpSeries),
                    'backgroundColor' => '#10b981',
                    'borderColor' => '#10b981',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected function getOptions(): array
    {
        return [
            'scales' => [
                'y' => [
                    'beginAtZero' => true,
                    'ticks' => [
                        'precision' => 0,
                    ],
                ],
            ],
        ];
    }

    /**
     * @param  Builder<Order>  $query
     * @return array<string, int>
     */
    private function dailySeries(Builder $query, string $column, int $days): array
    {
        $tz = (string) config('app.display_timezone');
        $endLocal = now()->timezone($tz)->endOfDay();
        $startLocal = now()->timezone($tz)->subDays($days - 1)->startOfDay();

        $series = [];
        for ($day = $startLocal->copy(); $day->lte($endLocal); $day->addDay()) {
            $series[$day->toDateString()] = 0;
        }

        $timestamps = $query
            ->whereNotNull($column)
            ->whereBetween($column, [$startLocal->copy()->utc(), $endLocal->copy()->utc()])
            ->pluck($column);

        foreach ($timestamps as $timestamp) {
            if ($timestamp === null) {
                continue;
            }
            $localDate = $timestamp instanceof CarbonInterface
                ? $timestamp->copy()->timezone($tz)->toDateString()
                : Carbon::parse((string) $timestamp, 'UTC')->timezone($tz)->toDateString();
            if (array_key_exists($localDate, $series)) {
                $series[$localDate]++;
            }
        }

        return $series;
    }
}
