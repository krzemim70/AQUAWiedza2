<?php

namespace App\Filament\Resources\Shops\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Odstępstwa od progu aktywacji przyznane sklepowi (tylko do odczytu). */
class ActivationExceptionsRelationManager extends RelationManager
{
    protected static string $relationship = 'activationExceptions';

    protected static ?string $title = 'Odstępstwa od progu aktywacji';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('effective_from', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('granter'))
            ->columns([
                TextColumn::make('effective_from')
                    ->label('Obowiązuje od')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone')),
                TextColumn::make('effective_to')
                    ->label('Obowiązuje do')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone')),
                TextColumn::make('reason')
                    ->label('Powód')
                    ->wrap(),
                TextColumn::make('granter.name')
                    ->label('Przyznał')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label('Utworzono')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
