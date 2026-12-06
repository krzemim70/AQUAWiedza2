<?php

namespace App\Filament\Resources\ShopCategories;

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Actions\DeleteShopCategory;
use App\Domain\Shops\Actions\SaveShopCategory;
use App\Domain\Shops\Data\SaveShopCategoryData;
use App\Domain\Shops\Models\ShopCategory;
use App\Filament\Resources\ShopCategories\Pages\CreateShopCategory;
use App\Filament\Resources\ShopCategories\Pages\EditShopCategory;
use App\Filament\Resources\ShopCategories\Pages\ListShopCategories;
use App\Filament\StatusBadges;
use App\Filament\Support;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie kategoriami katalogu sklepu (`/admin/kategorie-sklepu`). */
class ShopCategoryResource extends Resource
{
    protected static ?string $model = ShopCategory::class;

    protected static ?string $slug = 'kategorie-sklepu';

    protected static ?string $modelLabel = 'kategoria sklepu';

    protected static ?string $pluralModelLabel = 'Kategorie sklepu';

    protected static ?string $navigationLabel = 'Kategorie sklepu';

    protected static string|UnitEnum|null $navigationGroup = 'Konta i sklepy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?int $navigationSort = 7;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', ShopCategory::class);
    }

    public static function canCreate(): bool
    {
        return Gate::allows('create', ShopCategory::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return Gate::allows('delete', $record);
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'slug', 'filter_value'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof ShopCategory) {
            return [];
        }

        return [
            'Slug' => $record->slug,
            'Obszar' => $record->area->label(),
            'Aktywna' => $record->active ? 'Tak' : 'Nie',
        ];
    }

    /** @return Builder<ShopCategory> */
    public static function getEloquentQuery(): Builder
    {
        return ShopCategory::query()->with(['parent', 'updater']);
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
                            Section::make('Podstawowe dane i mapowanie katalogu')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextInput::make('name')
                                        ->label('Nazwa kategorii')
                                        ->required()
                                        ->maxLength(120)
                                        ->live(onBlur: true)
                                        ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?ShopCategory $record): void {
                                            if ($record !== null || blank($state) || filled($get('slug'))) {
                                                return;
                                            }
                                            $set('slug', Str::slug($state));
                                        }),

                                    TextInput::make('slug')
                                        ->label('Adres URL (slug)')
                                        ->required()
                                        ->maxLength(120)
                                        ->regex('/^[a-z0-9-]+$/')
                                        ->prefix('/sklep/')
                                        ->helperText('Małe litery a-z, cyfry i myślniki.'),

                                    Select::make('parent_id')
                                        ->label('Dział nadrzędny')
                                        ->placeholder('Brak (dział główny)')
                                        ->options(fn (?ShopCategory $record): array => self::parentOptions($record))
                                        ->searchable()
                                        ->live()
                                        ->afterStateUpdated(function (mixed $state, Set $set): void {
                                            if (! is_numeric($state)) {
                                                return;
                                            }
                                            $parent = ShopCategory::query()->find((int) $state);
                                            if ($parent !== null) {
                                                $set('area', $parent->area->value);
                                            }
                                        }),

                                    Select::make('area')
                                        ->label('Obszar bazy wiedzy')
                                        ->options(self::areaOptions())
                                        ->required()
                                        ->live()
                                        ->disabled(fn (Get $get): bool => filled($get('parent_id')))
                                        ->dehydrated()
                                        ->afterStateUpdated(function (Set $set): void {
                                            $set('filter_column', null);
                                        }),

                                    Select::make('filter_column')
                                        ->label('Kolumna filtra')
                                        ->placeholder('Cały obszar (bez filtra)')
                                        ->options(fn (Get $get): array => self::filterColumnOptions($get('area')))
                                        ->required(fn (Get $get): bool => filled($get('parent_id')))
                                        ->searchable(),

                                    TextInput::make('filter_value')
                                        ->label('Wartość filtra')
                                        ->maxLength(255)
                                        ->required(fn (Get $get): bool => filled($get('filter_column')))
                                        ->helperText('Dokładna wartość z kolumny katalogu. Wiele wartości rozdziel średnikiem (;).'),

                                    TextInput::make('sort_order')
                                        ->label('Kolejność')
                                        ->numeric()
                                        ->integer()
                                        ->minValue(0)
                                        ->maxValue(100000)
                                        ->default(0)
                                        ->required(),

                                    Toggle::make('active')
                                        ->label('Aktywna w sklepie')
                                        ->default(true),
                                ]),

                            Section::make('Treści i metadane SEO')
                                ->columns(1)
                                ->schema([
                                    Textarea::make('intro')
                                        ->label('Wstęp (nad listą ofert)')
                                        ->rows(3)
                                        ->maxLength(2000),

                                    Textarea::make('description')
                                        ->label('Opis kategorii (pod paginacją)')
                                        ->rows(5)
                                        ->maxLength(10000),

                                    TextInput::make('seo_title')
                                        ->label('Tytuł SEO (maks. 65 znaków)')
                                        ->maxLength(65)
                                        ->helperText('Pozostaw puste, aby użyć domyślnego tytułu z nazwy kategorii.'),

                                    Textarea::make('seo_description')
                                        ->label('Opis SEO (meta description)')
                                        ->rows(3)
                                        ->maxLength(320)
                                        ->helperText('Pozostaw puste, aby użyć wstępu albo domyślnego opisu kategorii.'),
                                ]),
                        ]),

                    Section::make('Metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('public_url')
                                ->label('Adres publiczny')
                                ->state(function (?ShopCategory $record): string {
                                    if ($record === null) {
                                        return 'Powstanie po zapisaniu';
                                    }

                                    return $record->parent !== null
                                        ? url('/sklep/'.$record->parent->slug.'/'.$record->slug)
                                        : url('/sklep/'.$record->slug);
                                }),

                            TextEntry::make('updater_name')
                                ->label('Ostatnio zmienił')
                                ->state(fn (?ShopCategory $record): string => $record->updater->name ?? 'brak danych')
                                ->visible(fn (?ShopCategory $record): bool => $record !== null),

                            TextEntry::make('updated_at_display')
                                ->label('Ostatnia zmiana')
                                ->state(fn (?ShopCategory $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych')
                                ->visible(fn (?ShopCategory $record): bool => $record !== null),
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
                    ->description(fn (ShopCategory $record): string => $record->parent !== null
                        ? '/sklep/'.$record->parent->slug.'/'.$record->slug
                        : '/sklep/'.$record->slug)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('parent.name')
                    ->label('Dział nadrzędny')
                    ->placeholder('Dział główny')
                    ->sortable(),
                TextColumn::make('area')
                    ->label('Obszar')
                    ->badge()
                    ->formatStateUsing(fn (Area $state): string => $state->label())
                    ->color(fn (Area $state): string => StatusBadges::color($state))
                    ->icon(fn (Area $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('filter_mapping')
                    ->label('Filtr katalogu')
                    ->state(fn (ShopCategory $record): string => $record->filter_column !== null && $record->filter_value !== null
                        ? $record->filter_column.': '.$record->filter_value
                        : 'Cały obszar')
                    ->wrap(),
                TextColumn::make('sort_order')
                    ->label('Kolejność')
                    ->sortable(),
                IconColumn::make('active')
                    ->label('Aktywna')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label('Zmieniono')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('area')
                    ->label('Obszar')
                    ->options(self::areaOptions()),
                TernaryFilter::make('level')
                    ->label('Poziom')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Działy główne')
                    ->falseLabel('Podkategorie')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('parent_id'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('parent_id'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                TernaryFilter::make('active')
                    ->label('Aktywność')
                    ->placeholder('Wszystkie')
                    ->trueLabel('Aktywne')
                    ->falseLabel('Ukryte'),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->label('Edytuj'),
                    self::deleteRecordAction(),
                ])->label('Akcje'),
            ]);
    }

    public static function deleteRecordAction(bool $redirectToIndex = false): Action
    {
        $action = Action::make('deleteCategory')
            ->label('Usuń')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize(fn (ShopCategory $record): bool => Gate::allows('delete', $record))
            ->visible(fn (ShopCategory $record): bool => Gate::allows('delete', $record))
            ->requiresConfirmation()
            ->modalHeading('Usuń kategorię sklepu')
            ->modalDescription('Kategoria zostanie usunięta ze sklepu. Operacja jest zapisywana w dzienniku audytu.')
            ->modalSubmitActionLabel('Usuń kategorię')
            ->action(function (ShopCategory $record, Action $action): void {
                Support::run($action, fn () => app(DeleteShopCategory::class)->handle(Support::user(), $record));
            })
            ->successNotificationTitle('Usunięto kategorię sklepu');

        if ($redirectToIndex) {
            $action->successRedirectUrl(self::getUrl('index'));
        }

        return $action;
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?ShopCategory $existing = null): ShopCategory
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień administratora.');
        }

        $rawParent = $data['parent_id'] ?? null;
        $parentId = is_numeric($rawParent) ? (int) $rawParent : null;
        $rawArea = $data['area'] ?? null;
        $area = $rawArea instanceof Area ? $rawArea : (is_string($rawArea) ? Area::tryFrom($rawArea) : null);
        if ($area === null && $parentId !== null) {
            $area = ShopCategory::query()->find($parentId)?->area;
        }
        if ($area === null) {
            throw ValidationException::withMessages(['data.area' => 'Wybierz obszar bazy wiedzy.']);
        }

        try {
            return app(SaveShopCategory::class)->handle(
                $actor,
                new SaveShopCategoryData(
                    parentId: $parentId,
                    slug: is_string($data['slug'] ?? null) ? $data['slug'] : '',
                    name: is_string($data['name'] ?? null) ? $data['name'] : '',
                    area: $area,
                    filterColumn: is_string($data['filter_column'] ?? null) ? $data['filter_column'] : null,
                    filterValue: is_string($data['filter_value'] ?? null) ? $data['filter_value'] : null,
                    intro: is_string($data['intro'] ?? null) ? $data['intro'] : null,
                    description: is_string($data['description'] ?? null) ? $data['description'] : null,
                    seoTitle: is_string($data['seo_title'] ?? null) ? $data['seo_title'] : null,
                    seoDescription: is_string($data['seo_description'] ?? null) ? $data['seo_description'] : null,
                    sortOrder: is_numeric($data['sort_order'] ?? null) ? (int) $data['sort_order'] : 0,
                    active: (bool) ($data['active'] ?? true),
                ),
                $existing,
            );
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać kategorii sklepu')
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
            'index' => ListShopCategories::route('/'),
            'create' => CreateShopCategory::route('/create'),
            'edit' => EditShopCategory::route('/{record}/edit'),
        ];
    }

    /** @return array<string, string> */
    private static function areaOptions(): array
    {
        $options = [];
        foreach (Area::cases() as $area) {
            $options[$area->value] = $area->label();
        }

        return $options;
    }

    /** @return array<int, string> */
    private static function parentOptions(?ShopCategory $current): array
    {
        /** @var array<int, string> */
        return ShopCategory::query()
            ->roots()
            ->when($current !== null, fn (Builder $query): Builder => $query->whereKeyNot($current->id))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    /** @return array<string, string> */
    private static function filterColumnOptions(mixed $rawArea): array
    {
        $area = is_string($rawArea) ? Area::tryFrom($rawArea) : ($rawArea instanceof Area ? $rawArea : null);
        if ($area === null) {
            return [];
        }

        $options = [];
        foreach (ShopCategory::allowedFilterColumns($area) as $column) {
            $options[$column] = $column;
        }

        return $options;
    }
}
