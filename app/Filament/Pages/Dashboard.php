<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\AdminEcosystemChart;
use App\Filament\Widgets\AdminOrdersChart;
use App\Filament\Widgets\AdminOverviewWidget;
use App\Filament\Widgets\FailedJobsWidget;
use App\Filament\Widgets\LatestOrdersWidget;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Gate;

/** Pulpit operacyjny administratora z przełącznikiem okresu (7 / 30 / 90 dni) i widżetami kontraktowymi. */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static ?string $title = 'Pulpit';

    public static function canAccess(): bool
    {
        return Gate::allows('manage-settings');
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->columns(['default' => 1, 'sm' => 1])
            ->components([
                ToggleButtons::make('days')
                    ->label('Okres zestawień i wykresów')
                    ->options([
                        '7' => '7 dni',
                        '30' => '30 dni',
                        '90' => '90 dni',
                    ])
                    ->default('30')
                    ->inline()
                    ->grouped()
                    ->required(),
            ]);
    }

    /** @return array<string, int> */
    public function getColumns(): array
    {
        return [
            'default' => 1,
            'lg' => 2,
        ];
    }

    /** @return array<class-string<Widget>> */
    public function getWidgets(): array
    {
        return [
            AdminOverviewWidget::class,
            AdminOrdersChart::class,
            AdminEcosystemChart::class,
            LatestOrdersWidget::class,
            FailedJobsWidget::class,
        ];
    }
}
