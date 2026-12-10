<?php

namespace App\Filament\Resources\Entries\RelationManagers;

use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Filament\Resources\RecordSpecs\RecordSpecResource;
use App\Filament\StatusBadges;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** Specyfikacja strukturalna rekordu z dodawaniem, przejściem do edycji i weryfikacją. */
class SpecsRelationManager extends RelationManager
{
    protected static string $relationship = 'specs';

    protected static ?string $title = 'Specyfikacje';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('viewAny', RecordSpec::class);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('status')
                    ->label('Stan')
                    ->badge()
                    ->formatStateUsing(fn (RecordSpecStatus $state): string => $state->label())
                    ->color(fn (RecordSpecStatus $state): string => StatusBadges::color($state))
                    ->icon(fn (RecordSpecStatus $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('source_kind')
                    ->label('Źródło')
                    ->formatStateUsing(fn (SpecSourceKind $state): string => $state->label()),
                TextColumn::make('evidence_quote')
                    ->label('Cytat')
                    ->limit(70)
                    ->wrap(),
                TextColumn::make('ean')
                    ->label('EAN')
                    ->placeholder('brak danych'),
                TextColumn::make('verified_at')
                    ->label('Data weryfikacji')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('brak danych'),
            ])
            ->headerActions([
                Action::make('addSpec')
                    ->label('Dodaj specyfikację')
                    ->icon(Heroicon::OutlinedPlus)
                    ->visible(function (): bool {
                        /** @var Entry $owner */
                        $owner = $this->getOwnerRecord();

                        return ! $owner->spec()->exists() && Gate::allows('create', RecordSpec::class);
                    })
                    ->url(function (): string {
                        /** @var Entry $owner */
                        $owner = $this->getOwnerRecord();

                        return RecordSpecResource::getUrl('create', ['record_id' => $owner->record_id]);
                    }),
            ])
            ->recordActions([
                Action::make('editSpec')
                    ->label('Edytuj')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (RecordSpec $record): bool => Gate::allows('update', $record))
                    ->url(fn (RecordSpec $record): string => RecordSpecResource::getUrl('edit', ['record' => $record])),
                RecordSpecResource::verifyAction(),
            ]);
    }
}
