<?php

namespace App\Filament\Resources\Shops\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Placówki odbioru wybranego sklepu (tylko do odczytu). */
class LocationsRelationManager extends RelationManager
{
    protected static string $relationship = 'locations';

    protected static ?string $title = 'Placówki odbioru';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name')->label('Nazwa')->searchable(),
                TextColumn::make('city')->label('Miasto')->placeholder('brak danych')->searchable(),
                TextColumn::make('address')->label('Adres')->placeholder('brak danych')->wrap(),
                IconColumn::make('active')->label('Aktywna')->boolean(),
                TextColumn::make('phone')->label('Telefon')->placeholder('brak danych')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('opening_hours')->label('Godziny otwarcia')->placeholder('brak danych')->wrap()->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
