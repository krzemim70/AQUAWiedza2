<?php

namespace App\Filament\Widgets;

use App\Domain\Admin\Actions\BuildOperatorSummary;
use App\Filament\Support;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/** Rząd 2 (prawa połowa): dzienna liczba nowych kont użytkowników oraz nowych ofert opublikowanych przez sklepy. */
class AdminEcosystemChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 3;

    protected ?string $heading = 'Nowe konta i opublikowane oferty';

    protected ?string $maxHeight = '280px';

    public static function canView(): bool
    {
        return Gate::allows('manage-settings');
    }

    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<string, mixed> */
    protected function getData(): array
    {
        $days = (int) ($this->pageFilters['days'] ?? 30);
        $summary = app(BuildOperatorSummary::class)->handle(Support::user(), $days);

        $labels = array_map(
            static fn (string $date): string => Carbon::parse($date)->format('d.m'),
            array_keys($summary->dailyRegistrations),
        );

        return [
            'labels' => $labels,
            'datasets' => [
                [
                    'label' => 'Nowe konta',
                    'data' => array_values($summary->dailyRegistrations),
                    'borderColor' => '#0284c7',
                    'backgroundColor' => 'rgba(2, 132, 199, 0.12)',
                    'tension' => 0.3,
                ],
                [
                    'label' => 'Opublikowane oferty',
                    'data' => array_values($summary->dailyOffersPublished),
                    'borderColor' => '#176b68',
                    'backgroundColor' => 'rgba(23, 107, 104, 0.12)',
                    'tension' => 0.3,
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
