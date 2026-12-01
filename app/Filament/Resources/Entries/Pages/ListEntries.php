<?php

namespace App\Filament\Resources\Entries\Pages;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\StatusBadges;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListEntries extends ListRecords
{
    protected static string $resource = EntryResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $counts = Entry::query()
            ->inActiveBatch()
            ->join('catalog_records', 'catalog_records.id', '=', 'catalog_entries.record_id')
            ->selectRaw('catalog_records.area as area, COUNT(*) as aggregate')
            ->groupBy('catalog_records.area')
            ->pluck('aggregate', 'area')
            ->all();

        $total = (int) array_sum($counts);

        $tabs = [
            'all' => Tab::make('Wszystkie')
                ->badge($total),
        ];

        foreach (Area::cases() as $area) {
            $tabs[$area->value] = Tab::make($area->label())
                ->badge((int) ($counts[$area->value] ?? 0))
                ->badgeColor(StatusBadges::color($area))
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas(
                    'record',
                    fn (Builder $recordQuery) => $recordQuery->where('area', $area->value),
                ));
        }

        return $tabs;
    }
}
