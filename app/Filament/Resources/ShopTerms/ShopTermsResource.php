<?php

namespace App\Filament\Resources\ShopTerms;

use App\Domain\Shops\Models\ShopTermsVersion;
use App\Filament\Resources\ShopTerms\Pages\ListShopTerms;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use UnitEnum;

/** Wersjonowany Regulamin dla Sklepów (P2B): odczyt, podgląd treści i publikacja nowych wersji. */
class ShopTermsResource extends Resource
{
    protected static ?string $model = ShopTermsVersion::class;

    protected static ?string $slug = 'regulamin-sklepow';

    protected static ?string $modelLabel = 'wersja regulaminu';

    protected static ?string $pluralModelLabel = 'Regulamin dla sklepów';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 4;

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-settings');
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
        $tz = (string) config('app.display_timezone');

        return $table
            ->defaultSort('effective_from', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('publisher'))
            ->columns([
                TextColumn::make('version')->label('Wersja')->searchable(),
                TextColumn::make('title')->label('Tytuł')->searchable(),
                TextColumn::make('effective_from')->label('Obowiązuje od')->dateTime('d.m.Y H:i')->timezone($tz),
                TextColumn::make('publisher.email')->label('Opublikował')->placeholder('brak danych'),
                TextColumn::make('notified_at')->label('Powiadomiono sklepy')->dateTime('d.m.Y H:i')->timezone($tz)->placeholder('brak danych'),
            ])
            ->recordActions([
                Action::make('preview')
                    ->label('Podgląd')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(fn (ShopTermsVersion $record): string => "Wersja {$record->version}: {$record->title}")
                    ->modalContent(fn (ShopTermsVersion $record): HtmlString => new HtmlString(
                        '<div class="space-y-4 text-sm">'
                        .'<p><strong>Podsumowanie zmian:</strong> '.e($record->summary).'</p>'
                        .'<hr>'
                        .'<div class="whitespace-pre-line">'.nl2br(e($record->body)).'</div>'
                        .'</div>'
                    ))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Zamknij'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListShopTerms::route('/')];
    }
}
