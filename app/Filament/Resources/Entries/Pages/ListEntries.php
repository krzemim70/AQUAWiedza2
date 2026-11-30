<?php

namespace App\Filament\Resources\Entries\Pages;

use App\Domain\KnowledgeBase\Actions\AddDecoration;
use App\Domain\KnowledgeBase\Models\Area;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Support;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ListRecords;

class ListEntries extends ListRecords
{
    protected static string $resource = EntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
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
}
