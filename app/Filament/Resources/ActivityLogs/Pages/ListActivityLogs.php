<?php

namespace App\Filament\Resources\ActivityLogs\Pages;

use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;

/** Lista wpisów audytu z zakładkami obszarów (bez możliwości tworzenia, edycji i usuwania). */
class ListActivityLogs extends ListRecords
{
    protected static string $resource = ActivityLogResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = Activity::query()
            ->selectRaw('log_name, COUNT(*) as aggregate')
            ->groupBy('log_name')
            ->pluck('aggregate', 'log_name')
            ->all();

        $total = (int) array_sum($counts);
        $operatorCount = Activity::query()->whereNotNull('causer_id')->count();

        return [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
            'operators' => Tab::make('Działania operatorów')
                ->badge($operatorCount)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('causer_id')),
            'shop_applications' => Tab::make('Zgłoszenia sklepów')
                ->badge((int) ($counts['shop_applications'] ?? 0))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('log_name', 'shop_applications')),
            'catalog_record_specs' => Tab::make('Specyfikacje')
                ->badge((int) ($counts['catalog_record_specs'] ?? 0))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('log_name', 'catalog_record_specs')),
            'shop_reviews' => Tab::make('Opinie')
                ->badge((int) ($counts['shop_reviews'] ?? 0))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('log_name', 'shop_reviews')),
            'default' => Tab::make('System i katalog')
                ->badge((int) ($counts['default'] ?? 0))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('log_name', 'default')),
        ];
    }
}
