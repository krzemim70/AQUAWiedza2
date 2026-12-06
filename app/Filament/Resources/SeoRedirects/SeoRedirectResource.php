<?php

namespace App\Filament\Resources\SeoRedirects;

use App\Domain\Seo\Actions\DeleteSeoRedirect;
use App\Domain\Seo\Actions\SaveSeoRedirect;
use App\Domain\Seo\Data\SaveSeoRedirectData;
use App\Domain\Seo\Models\SeoRedirect;
use App\Filament\Resources\SeoRedirects\Pages\ListSeoRedirects;
use App\Filament\Support;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/** Panel zarządzania przekierowaniami 301 z ochroną przed Open Redirect i pętlami. */
class SeoRedirectResource extends Resource
{
    protected static ?string $model = SeoRedirect::class;

    protected static ?string $slug = 'przekierowania';

    protected static ?string $modelLabel = 'przekierowanie 301';

    protected static ?string $pluralModelLabel = 'Przekierowania 301';

    protected static ?string $navigationLabel = 'Przekierowania 301';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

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

    /** @return Builder<SeoRedirect> */
    public static function getEloquentQuery(): Builder
    {
        return SeoRedirect::query()->with('updater');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('source_path')
                    ->label('Ścieżka źródłowa')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('target_path')
                    ->label('Ścieżka docelowa')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                IconColumn::make('active')
                    ->label('Aktywne')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('reason')
                    ->label('Powód')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('updater.name')
                    ->label('Zmienił')
                    ->placeholder('brak danych')
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label('Zmieniono')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                TernaryFilter::make('active')
                    ->label('Status')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Aktywne')
                    ->falseLabel('Nieaktywne'),
            ])
            ->recordActions([
                Action::make('edit')
                    ->label('Edytuj')
                    ->authorize(fn (): bool => Gate::allows('manage-settings'))
                    ->modalHeading('Edytuj przekierowanie 301')
                    ->fillForm(fn (SeoRedirect $record): array => [
                        'source_path' => $record->source_path,
                        'target_path' => $record->target_path,
                        'active' => $record->active,
                        'reason' => $record->reason,
                    ])
                    ->schema(self::formFields())
                    ->action(fn (SeoRedirect $record, array $data, Action $action) => Support::run($action, function () use ($record, $data): void {
                        app(SaveSeoRedirect::class)->handle(new SaveSeoRedirectData(
                            actor: Support::user(),
                            sourcePath: (string) ($data['source_path'] ?? ''),
                            targetPath: (string) ($data['target_path'] ?? ''),
                            active: (bool) ($data['active'] ?? false),
                            reason: is_string($data['reason'] ?? null) ? $data['reason'] : null,
                            id: $record->id,
                        ));
                    }))
                    ->successNotificationTitle('Zapisano przekierowanie 301'),

                Action::make('delete')
                    ->label('Usuń')
                    ->color('danger')
                    ->authorize(fn (): bool => Gate::allows('manage-settings'))
                    ->requiresConfirmation()
                    ->modalHeading('Usuń przekierowanie 301')
                    ->modalDescription('Przekierowanie zostanie trwale usunięte. Podaj powód do dziennika audytu.')
                    ->schema([
                        TextInput::make('reason')
                            ->label('Powód usunięcia')
                            ->required()
                            ->maxLength(255),
                    ])
                    ->action(fn (SeoRedirect $record, array $data, Action $action) => Support::run($action, function () use ($record, $data): void {
                        app(DeleteSeoRedirect::class)->handle(
                            Support::user(),
                            $record,
                            (string) ($data['reason'] ?? ''),
                        );
                    }))
                    ->successNotificationTitle('Usunięto przekierowanie 301'),
            ]);
    }

    /** @return list<TextInput|Toggle> */
    public static function formFields(): array
    {
        return [
            TextInput::make('source_path')
                ->label('Ścieżka źródłowa')
                ->placeholder('/stary-adres')
                ->required()
                ->maxLength(255)
                ->helperText('Względna ścieżka w serwisie zaczynająca się od /, bez domeny i bez parametrów ?.'),
            TextInput::make('target_path')
                ->label('Ścieżka docelowa')
                ->placeholder('/nowy-adres')
                ->required()
                ->maxLength(255)
                ->helperText('Względna ścieżka w serwisie zaczynająca się od / (może zawierać parametry ?).'),
            Toggle::make('active')
                ->label('Aktywne')
                ->default(true),
            TextInput::make('reason')
                ->label('Powód')
                ->maxLength(255),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSeoRedirects::route('/'),
        ];
    }
}
