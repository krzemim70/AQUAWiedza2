<?php

namespace App\Filament\Resources\Entries\Pages;

use App\Domain\KnowledgeBase\Actions\AddDecoration;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\StatusBadges;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListEntries extends ListRecords
{
    protected static string $resource = EntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Dodaj rekord'),
            Action::make('addDecoration')->label('Dodaj dekorację')->authorize('manage-knowledge')
                ->schema([
                    TextInput::make('id')->label('ID dekoracji (DK i cyfry)')->required()->regex('/^DK[0-9]{1,62}$/D'),
                    TextInput::make('name')->label('Nazwa')->required()->maxLength(255),
                    Select::make('kind')->label('Rodzaj')->options(array_combine(Area::DECORATION_KINDS, Area::DECORATION_KINDS))->required(),
                ])
                ->action(fn (Action $action, array $data) => Support::run($action, fn () => app(AddDecoration::class)
                    ->handle(Support::user(), $data['id'], $data['name'], $data['kind'])))
                ->successNotificationTitle('Dodano dekorację do katalogu'),
        ];
    }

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
