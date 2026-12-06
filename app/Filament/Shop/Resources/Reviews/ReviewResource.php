<?php

namespace App\Filament\Shop\Resources\Reviews;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Filament\Shop\Resources\Reviews\Pages\ListReviews;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ReviewResource extends Resource
{
    protected static ?string $model = Review::class;

    protected static ?string $slug = 'opinie';

    protected static ?string $modelLabel = 'opinia';

    protected static ?string $pluralModelLabel = 'Opinie o sklepie';

    protected static string|UnitEnum|null $navigationGroup = 'Analizy i opinie';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        $user = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $user instanceof User && $shop instanceof Shop
            && app(ResolveAccess::class)->handle($user, Feature::ShopPanel)->allowed
            && app(Access::class)->isMember($user, $shop->id);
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
            ->columns([
                TextColumn::make('rating')
                    ->label('Ocena (1-5)')
                    ->badge()
                    ->color(fn (int $state): string => $state >= 4 ? 'success' : ($state === 3 ? 'warning' : 'danger'))
                    ->sortable(),
                TextColumn::make('comment')
                    ->label('Komentarz')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->state(fn (Review $record): ?string => $record->hidden_reason === null ? $record->comment : null),
                TextColumn::make('visibility')
                    ->label('Widoczność')
                    ->badge()
                    ->state(fn (Review $record): string => $record->hidden_reason === null ? 'Widoczna' : 'Ukryta')
                    ->color(fn (string $state): string => $state === 'Widoczna' ? 'success' : 'danger')
                    ->icon(fn (string $state): Heroicon => $state === 'Widoczna' ? Heroicon::OutlinedEye : Heroicon::OutlinedEyeSlash),
                TextColumn::make('created_at')
                    ->label('Dodano')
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
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReviews::route('/')];
    }
}
