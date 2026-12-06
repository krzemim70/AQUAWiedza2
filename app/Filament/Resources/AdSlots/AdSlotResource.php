<?php

namespace App\Filament\Resources\AdSlots;

use App\Domain\Campaigns\Actions\SaveAdSlot;
use App\Domain\Campaigns\Data\AdSlotData;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\Campaigns\Models\AdSlotMode;
use App\Filament\Resources\AdSlots\Pages\EditAdSlot;
use App\Filament\Resources\AdSlots\Pages\ListAdSlots;
use App\Filament\StatusBadges;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie slotami reklamowymi (`/admin/sloty-reklamowe`). */
class AdSlotResource extends Resource
{
    protected static ?string $model = AdSlot::class;

    protected static ?string $slug = 'sloty-reklamowe';

    protected static ?string $modelLabel = 'slot reklamowy';

    protected static ?string $pluralModelLabel = 'Sloty reklamowe';

    protected static ?string $navigationLabel = 'Sloty reklamowe';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static ?int $navigationSort = 7;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('viewAny', AdSlot::class);
    }

    public static function canCreate(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('create', AdSlot::class);
    }

    public static function canEdit(Model $record): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('delete', $record);
    }

    /** @return Builder<AdSlot> */
    public static function getEloquentQuery(): Builder
    {
        return AdSlot::query()
            ->with('updater')
            ->withCount('banners');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Section::make('Konfiguracja slotu')
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->columns(2)
                        ->schema([
                            TextInput::make('code')
                                ->label('Kod slotu')
                                ->disabled()
                                ->dehydrated(false),

                            TextInput::make('name')
                                ->label('Nazwa slotu')
                                ->required()
                                ->maxLength(120),

                            Select::make('mode')
                                ->label('Tryb wyświetlania')
                                ->options(AdSlotMode::options())
                                ->required()
                                ->helperText('Określa kolejność wyboru między banerami własnymi a kodem sieci zewnętrznej.'),

                            Toggle::make('active')
                                ->label('Slot aktywny')
                                ->helperText('Wyłączony slot nie wyświetla ani banerów własnych, ani kodu zewnętrznego.'),

                            TextInput::make('external_provider')
                                ->label('Dostawca sieci zewnętrznej')
                                ->maxLength(120)
                                ->placeholder('Np. Google AdSense')
                                ->helperText('Opcjonalna nazwa sieci reklamowej dla celów organizacyjnych.')
                                ->columnSpanFull(),

                            Textarea::make('external_html')
                                ->label('Kod zewnętrzny (HTML)')
                                ->rows(6)
                                ->maxLength(20000)
                                ->helperText('Renderowany wyłącznie po zgodzie marketingowej i przy włączonych reklamach zewnętrznych w ustawieniach, nigdy na stronach prywatnych, w koszyku, płatnościach ani panelach.')
                                ->columnSpanFull(),
                        ]),

                    Section::make('Stan i metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('mode_badge')
                                ->label('Bieżący tryb')
                                ->badge()
                                ->state(fn (?AdSlot $record): string => $record !== null ? $record->mode->label() : 'brak danych')
                                ->color(fn (?AdSlot $record): string => $record !== null ? StatusBadges::color($record->mode) : 'gray')
                                ->icon(fn (?AdSlot $record): ?Heroicon => $record !== null ? StatusBadges::icon($record->mode) : null),

                            TextEntry::make('banners_total')
                                ->label('Przypisane banery')
                                ->state(fn (?AdSlot $record): string => $record !== null ? (string) $record->banners()->count() : '0'),

                            TextEntry::make('updater_name')
                                ->label('Ostatnia edycja')
                                ->state(fn (?AdSlot $record): string => $record->updater->name ?? 'brak danych'),

                            TextEntry::make('updated_at_display')
                                ->label('Zmieniono')
                                ->state(fn (?AdSlot $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->columns([
                TextColumn::make('code')
                    ->label('Kod')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('mode')
                    ->label('Tryb')
                    ->badge()
                    ->formatStateUsing(fn (AdSlotMode $state): string => $state->label())
                    ->color(fn (AdSlotMode $state): string => StatusBadges::color($state))
                    ->icon(fn (AdSlotMode $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktywny' : 'Wyłączony')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('external_provider')
                    ->label('Dostawca zewnętrzny')
                    ->placeholder('brak danych')
                    ->toggleable(),
                TextColumn::make('banners_count')
                    ->label('Banery')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Ostatnia zmiana')
                    ->dateTime('d.m.Y H:i')
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('mode')
                    ->label('Tryb')
                    ->options(AdSlotMode::options()),
                TernaryFilter::make('active')
                    ->label('Status')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Aktywne')
                    ->falseLabel('Wyłączone'),
            ])
            ->recordActions([
                EditAction::make()->label('Edytuj'),
            ]);
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, AdSlot $existing): AdSlot
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień administratora.');
        }

        $rawMode = $data['mode'] ?? null;
        $mode = $rawMode instanceof AdSlotMode
            ? $rawMode
            : (is_string($rawMode) ? (AdSlotMode::tryFrom($rawMode) ?? $existing->mode) : $existing->mode);

        try {
            return app(SaveAdSlot::class)->handle(
                $actor,
                $existing,
                new AdSlotData(
                    mode: $mode,
                    active: (bool) ($data['active'] ?? false),
                    externalHtml: is_string($data['external_html'] ?? null) ? $data['external_html'] : null,
                    externalProvider: is_string($data['external_provider'] ?? null) ? $data['external_provider'] : null,
                    name: is_string($data['name'] ?? null) ? $data['name'] : $existing->name,
                ),
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać slotu reklamowego')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $prefixed['data.'.$key] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }
    }

    public static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAdSlots::route('/'),
            'edit' => EditAdSlot::route('/{record}/edit'),
        ];
    }
}
