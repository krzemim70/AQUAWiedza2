<?php

namespace App\Filament\Resources\ShopDpa;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\SettingVersion;
use App\Domain\Shops\Models\ShopDpaAcceptance;
use App\Filament\Resources\ShopDpa\Pages\ListShopDpa;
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

/** Wersjonowana umowa powierzenia przetwarzania danych RODO (art. 28) dla modułu Sklep i Magazyn. */
class ShopDpaResource extends Resource
{
    protected static ?string $model = SettingVersion::class;

    protected static ?string $slug = 'umowa-powierzenia';

    protected static ?string $modelLabel = 'wersja umowy powierzenia';

    protected static ?string $pluralModelLabel = 'Umowa powierzenia RODO';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 5;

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
            ->modifyQueryUsing(fn ($query) => $query->where('key', SettingKey::ShopDpaTerms->value)->with('author'))
            ->emptyStateHeading('Domyślna wersja robocza (1.0)')
            ->emptyStateDescription('Brak nadpisanych wersji w bazie. Obowiązuje domyślny szkic z ustawień (projekt do weryfikacji prawnika).')
            ->columns([
                TextColumn::make('version')
                    ->label('Wersja')
                    ->getStateUsing(fn (SettingVersion $record): string => self::payload($record)['version']),
                TextColumn::make('title')
                    ->label('Tytuł')
                    ->getStateUsing(fn (SettingVersion $record): string => self::payload($record)['title'])
                    ->wrap(),
                TextColumn::make('effective_from')
                    ->label('Obowiązuje od')
                    ->dateTime('d.m.Y H:i')
                    ->timezone($tz),
                TextColumn::make('author.email')
                    ->label('Opublikował')
                    ->placeholder('brak danych'),
                TextColumn::make('reason')
                    ->label('Powód zmiany')
                    ->limit(60),
                TextColumn::make('acceptances')
                    ->label('Akceptacje sklepów')
                    ->getStateUsing(fn (SettingVersion $record): int => ShopDpaAcceptance::query()
                        ->where('version', self::payload($record)['version'])
                        ->count()),
            ])
            ->recordActions([
                Action::make('preview')
                    ->label('Podgląd')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading(function (SettingVersion $record): string {
                        $payload = self::payload($record);

                        return "Wersja {$payload['version']}: {$payload['title']}";
                    })
                    ->modalContent(function (SettingVersion $record): HtmlString {
                        $payload = self::payload($record);

                        return new HtmlString(
                            '<div class="space-y-4 text-sm">'
                            .'<p><strong>Podsumowanie zmian:</strong> '.e($payload['summary']).'</p>'
                            .'<hr>'
                            .'<div class="whitespace-pre-line">'.nl2br(e($payload['body'])).'</div>'
                            .'</div>'
                        );
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Zamknij'),
            ]);
    }

    /** @return array{version: string, title: string, summary: string, body: string} */
    public static function payload(SettingVersion $record): array
    {
        $value = is_array($record->value) ? $record->value : [];

        return [
            'version' => (string) ($value['version'] ?? 'brak danych'),
            'title' => (string) ($value['title'] ?? 'brak danych'),
            'summary' => (string) ($value['summary'] ?? ''),
            'body' => (string) ($value['body'] ?? ''),
        ];
    }

    public static function getPages(): array
    {
        return ['index' => ListShopDpa::route('/')];
    }
}
