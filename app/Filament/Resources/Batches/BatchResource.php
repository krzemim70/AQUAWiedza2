<?php

namespace App\Filament\Resources\Batches;

use App\Domain\KnowledgeBase\Actions\ActivateBatch;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Filament\Resources\Batches\Pages\ListBatches;
use App\Filament\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Partie importu bazy wiedzy: stan, liczby rekordów i przywracanie wcześniejszej partii. */
class BatchResource extends Resource
{
    protected static ?string $model = Batch::class;

    protected static ?string $slug = 'importy';

    protected static ?string $modelLabel = 'import';

    protected static ?string $pluralModelLabel = 'Importy katalogu';

    protected static ?string $navigationLabel = 'Importy katalogu';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?int $navigationSort = 3;

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Oczekujące partie importu katalogu';

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-knowledge');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = Batch::query()
            ->where('state', Batch::PENDING)
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'info';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('author'))
            ->columns([
                TextColumn::make('id')->label('Partia'),
                TextColumn::make('state')->label('Stan')->badge()
                    ->formatStateUsing(fn (string $state): string => self::states()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        Batch::ACTIVE => 'success',
                        Batch::PENDING => 'info',
                        Batch::FAILED => 'danger',
                        default => 'gray',
                    })
                    ->icon(fn (string $state): Heroicon => match ($state) {
                        Batch::ACTIVE => Heroicon::OutlinedCheckCircle,
                        Batch::PENDING => Heroicon::OutlinedClock,
                        Batch::FAILED => Heroicon::OutlinedXCircle,
                        default => Heroicon::OutlinedArchiveBox,
                    }),
                TextColumn::make('counts')->label('Rekordy')
                    ->getStateUsing(fn (Batch $r) => implode(', ', array_map(fn (string $area, int $n) => "$area: $n", array_keys($r->counts), $r->counts)) ?: null)
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('errors')->label('Błędy')
                    ->getStateUsing(fn (Batch $r) => count($r->errors) ?: 'brak'),
                TextColumn::make('author.name')->label('Autor')
                    ->placeholder('konsola')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Utworzono')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('activated_at')->label('Aktywowano')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('brak danych'),
            ])
            ->filters([
                SelectFilter::make('state')->label('Stan')->options(self::states()),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('showErrors')
                        ->label('Błędy importu')
                        ->icon(Heroicon::OutlinedExclamationTriangle)
                        ->color('danger')
                        ->visible(fn (Batch $record): bool => $record->errors !== [])
                        ->modalHeading(fn (Batch $record): string => 'Błędy importu partii #'.$record->id)
                        ->modalContent(fn (Batch $record): HtmlString => self::errorsModalContent($record))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Zamknij'),
                    Action::make('activate')
                        ->label('Aktywuj')
                        ->icon(Heroicon::OutlinedCheckCircle)
                        ->color('success')
                        ->authorize('manage-knowledge')
                        ->visible(fn (Batch $record): bool => in_array($record->state, [Batch::PENDING, Batch::SUPERSEDED], true))
                        ->requiresConfirmation()
                        ->action(fn (Batch $record, Action $action) => Support::run(
                            $action,
                            fn () => app(ActivateBatch::class)->handle($record, Support::user()),
                        ))
                        ->successNotificationTitle('Aktywowano partię'),
                ])->label('Akcje'),
            ]);
    }

    public static function errorsModalContent(Batch $record): HtmlString
    {
        $items = array_map(
            static fn (string $error): string => '<li>'.e($error).'</li>',
            $record->errors,
        );

        return new HtmlString(
            '<div class="max-h-96 overflow-x-auto overflow-y-auto text-sm">'
            .'<ol class="list-decimal space-y-1 pl-5">'.implode('', $items).'</ol>'
            .'</div>',
        );
    }

    /** @return array<string, string> */
    private static function states(): array
    {
        return [
            Batch::PENDING => 'Zapisana',
            Batch::ACTIVE => 'Aktywna',
            Batch::SUPERSEDED => 'Zastąpiona',
            Batch::FAILED => 'Odrzucona',
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListBatches::route('/')];
    }
}
