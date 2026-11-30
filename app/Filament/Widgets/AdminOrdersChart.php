<?php

namespace App\Filament\Widgets;

use App\Domain\Admin\Actions\BuildOperatorSummary;
use App\Filament\Support;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/** Rząd 2 (lewa połowa): dzienna liczba zamówień złożonych względem odebranych w strefie wyświetlania. */
class AdminOrdersChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 2;

    protected ?string $heading = 'Zamówienia: złożone i odebrane';

    protected ?string $maxHeight = '280px';

    public static function canView(): bool
    {
        return Gate::allows('manage-settings');
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $days = (int) ($this->pageFilters['days'] ?? 30);
        $summary = app(BuildOperatorSummary::class)->handle(Support::user(), $days);

        $labels = array_map(
            static fn (string $date): string => Carbon::parse($date)->format('d.m'),
            array_keys($summary->dailyOrdersCreated),
        );

        return [
            'labels' => $labels,
            'datasets' => [
                [
                    'label' => 'Złożone',
                    'data' => array_values($summary->dailyOrdersCreated),
                    'backgroundColor' => '#176b68',
                    'borderColor' => '#176b68',
                ],
                [
                    'label' => 'Odebrane',
                    'data' => array_values($summary->dailyOrdersPickedUp),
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
}
