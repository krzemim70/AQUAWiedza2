<?php

namespace App\Filament\Resources\ServiceCategories;

use App\Domain\Shops\Services\Actions\SaveServiceCategory;
use App\Domain\Shops\Services\Data\ServiceCategoryData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Filament\Resources\ServiceCategories\Pages\CreateServiceCategory;
use App\Filament\Resources\ServiceCategories\Pages\EditServiceCategory;
use App\Filament\Resources\ServiceCategories\Pages\ListServiceCategories;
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

/** Zarządzanie kategoriami usług i ich metadanymi SEO (`/admin/kategorie-uslug`). */
class ServiceCategoryResource extends Resource
{
    protected static ?string $model = ServiceCategory::class;

    protected static ?string $slug = 'kategorie-uslug';

    protected static ?string $modelLabel = 'kategoria usług';

    protected static ?string $pluralModelLabel = 'Kategorie usług';

    protected static ?string $navigationLabel = 'Kategorie usług';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = 9;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('viewAny', ServiceCategory::class);
    }

    public static function canCreate(): bool
    {
        $user = self::actor();

        return $user !== null && Gate::forUser($user)->allows('create', ServiceCategory::class);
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

    /** @return Builder<ServiceCategory> */
    public static function getEloquentQuery(): Builder
    {
        return ServiceCategory::query()
            ->with(['parent', 'updater'])
            ->withCount(['offers', 'children']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Grid::make(1)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Section::make('Dane kategorii usług')
                                ->columns(2)
                                ->schema([
                                    TextInput::make('name')
                                        ->label('Nazwa')
                                        ->required()
                                        ->maxLength(120),

                                    TextInput::make('slug')
                                        ->label('Slug URL')
                                        ->maxLength(120)
                                        ->placeholder('np. zakladanie-akwarium')
                                        ->helperText('Pozostaw puste, aby wygenerować automatycznie z nazwy.'),

                                    Select::make('parent_id')
                                        ->label('Kategoria nadrzędna (opcjonalnie)')
                                        ->placeholder('Kategoria główna (poziom 1)')
                                        ->options(fn (?ServiceCategory $record): array => ServiceCategory::query()
                                            ->whereNull('parent_id')
                                            ->when($record !== null, fn (Builder $q) => $q->whereKeyNot($record->id))
                                            ->orderBy('sort_order')
                                            ->orderBy('name')
                                            ->pluck('name', 'id')
                                            ->all())
                                        ->disabled(fn (?ServiceCategory $record): bool => $record !== null && $record->children()->exists())
                                        ->helperText('Drzewo kategorii ma maksymalnie dwa poziomy.')
                                        ->nullable(),

                                    TextInput::make('sort_order')
                                        ->label('Kolejność')
                                        ->numeric()
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(100000)
                                        ->default(0)
                                        ->required(),

                                    Toggle::make('active')
                                        ->label('Kategoria aktywna')
                                        ->default(true)
                                        ->columnSpanFull(),

                                    Textarea::make('intro')
                                        ->label('Krótki wstęp')
                                        ->rows(3)
                                        ->maxLength(1000)
                                        ->columnSpanFull(),

                                    Textarea::make('description')
                                        ->label('Opis kategorii')
                                        ->rows(5)
                                        ->maxLength(20000)
                                        ->columnSpanFull(),
                                ]),

                            Section::make('SEO')
                                ->schema([
                                    TextInput::make('seo_title')
                                        ->label('Tytuł SEO')
                                        ->maxLength(160)
                                        ->helperText('Zalecane 60 do 65 znaków (z sufiksem „ | Aikwarium”).'),

                                    Textarea::make('seo_description')
                                        ->label('Opis SEO (meta description)')
                                        ->rows(3)
                                        ->maxLength(320)
                                        ->helperText('Zalecane 150 do 160 znaków.'),
                                ]),
                        ]),

                    Section::make('Metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('offers_total')
                                ->label('Przypisane oferty usług')
                                ->state(fn (?ServiceCategory $record): string => $record !== null ? (string) $record->offers()->count() : '0'),

                            TextEntry::make('updater_name')
                                ->label('Ostatnia edycja')
                                ->state(fn (?ServiceCategory $record): string => $record->updater->name ?? 'brak danych'),

                            TextEntry::make('updated_at_display')
                                ->label('Zmieniono')
                                ->state(fn (?ServiceCategory $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'Powstanie po zapisaniu'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('name')
                    ->label('Nazwa')
                    ->searchable()
                    ->sortable()
                    ->description(fn (ServiceCategory $r): ?string => $r->parent !== null ? 'Podkategoria: '.$r->parent->name : null),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label('Kolejność')
                    ->sortable(),
                TextColumn::make('active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktywna' : 'Wyłączona')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                TextColumn::make('offers_count')
                    ->label('Oferty')
                    ->sortable(),
                TextColumn::make('seo_title')
                    ->label('Tytuł SEO')
                    ->placeholder('brak danych')
                    ->limit(40)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Zmieniono')
                    ->dateTime('d.m.Y H:i')
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('level')
                    ->label('Poziom')
                    ->options([
                        'root' => 'Kategorie główne',
                        'child' => 'Podkategorie',
                    ])
                    ->query(function (Builder $query, array $data) {
                        return match ($data['value'] ?? null) {
                            'root' => $query->whereNull('parent_id'),
                            'child' => $query->whereNotNull('parent_id'),
                            default => $query,
                        };
                    }),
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
    public static function saveFromForm(array $data, ?ServiceCategory $existing = null): ServiceCategory
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień administratora.');
        }

        try {
            return app(SaveServiceCategory::class)->handle(
                $actor,
                new ServiceCategoryData(
                    name: is_string($data['name'] ?? null) ? $data['name'] : '',
                    slug: is_string($data['slug'] ?? null) ? $data['slug'] : '',
                    parentId: filled($data['parent_id'] ?? null) ? (int) $data['parent_id'] : null,
                    intro: is_string($data['intro'] ?? null) ? $data['intro'] : null,
                    description: is_string($data['description'] ?? null) ? $data['description'] : null,
                    seoTitle: is_string($data['seo_title'] ?? null) ? $data['seo_title'] : null,
                    seoDescription: is_string($data['seo_description'] ?? null) ? $data['seo_description'] : null,
                    sortOrder: (int) ($data['sort_order'] ?? 0),
                    active: (bool) ($data['active'] ?? true),
                ),
                $existing,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać kategorii usług')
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
            'index' => ListServiceCategories::route('/'),
            'create' => CreateServiceCategory::route('/create'),
            'edit' => EditServiceCategory::route('/{record}/edit'),
        ];
    }
}
