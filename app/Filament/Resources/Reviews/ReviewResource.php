<?php

namespace App\Filament\Resources\Reviews;

use App\Domain\Shops\Actions\SetReviewVisibility;
use App\Domain\Shops\Models\Review;
use App\Filament\Resources\Reviews\Pages\ListReviews;
use App\Filament\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class ReviewResource extends Resource
{
    protected static ?string $model = Review::class;

    protected static ?string $slug = 'opinie';

    protected static ?string $modelLabel = 'opinia';

    protected static ?string $pluralModelLabel = 'Opinie o sklepach';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 5;

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-users');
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

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('shop'))
            ->columns([
                TextColumn::make('shop.name')->label('Sklep')->searchable(),
                TextColumn::make('rating')->label('Ocena (1-5)')->sortable(),
                TextColumn::make('comment')->label('Komentarz')->placeholder('brak danych')->wrap()->searchable(),
                TextColumn::make('visibility')->label('Widoczność')->badge()
                    ->state(fn (Review $record): string => $record->hidden_reason === null ? 'Widoczna' : 'Ukryta')
                    ->color(fn (string $state): string => $state === 'Widoczna' ? 'success' : 'danger')
                    ->icon(fn (string $state): Heroicon => $state === 'Widoczna' ? Heroicon::OutlinedEye : Heroicon::OutlinedEyeSlash),
                TextColumn::make('hidden_reason')->label('Powód ukrycia')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label('Dodano')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('visible')
                    ->label('Widoczność')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Widoczne')
                    ->falseLabel('Ukryte')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNull('hidden_reason'),
                        false: fn (Builder $query) => $query->whereNotNull('hidden_reason'),
                        blank: fn (Builder $query) => $query,
                    ),
                SelectFilter::make('rating')
                    ->label('Ocena')
                    ->options([
                        '5' => '5',
                        '4' => '4',
                        '3' => '3',
                        '2' => '2',
                        '1' => '1',
                    ]),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('hide')
                        ->label('Ukryj opinię')
                        ->icon(Heroicon::OutlinedEyeSlash)
                        ->color('danger')
                        ->authorize('manage-users')
                        ->visible(fn (Review $record): bool => $record->hidden_reason === null)
                        ->requiresConfirmation()
                        ->extraAttributes(['style' => 'min-height: 2.75rem'])
                        ->schema([Textarea::make('reason')->label('Powód ukrycia')->required()->maxLength(255)])
                        ->action(fn (Review $record, array $data, Action $action) => Support::run(
                            $action,
                            fn () => app(SetReviewVisibility::class)->handle(Support::user(), $record, visible: false, reason: $data['reason']),
                        ))
                        ->successNotificationTitle('Opinia została ukryta'),
                    Action::make('restore')
                        ->label('Przywróć opinię')
                        ->icon(Heroicon::OutlinedEye)
                        ->color('success')
                        ->authorize('manage-users')
                        ->visible(fn (Review $record): bool => $record->hidden_reason !== null)
                        ->requiresConfirmation()
                        ->extraAttributes(['style' => 'min-height: 2.75rem'])
                        ->action(fn (Review $record, Action $action) => Support::run(
                            $action,
                            fn () => app(SetReviewVisibility::class)->handle(Support::user(), $record, visible: true),
                        ))
                        ->successNotificationTitle('Opinia została przywrócona'),
                ])->label('Akcje'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReviews::route('/')];
    }
}
