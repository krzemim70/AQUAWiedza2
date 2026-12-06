<?php

namespace App\Filament\Resources\SeoEntries;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Seo\Actions\SaveSeoEntry;
use App\Domain\Seo\Data\SaveSeoEntryData;
use App\Domain\Seo\Models\SeoEntry;
use App\Domain\Seo\SeoPageRegistry;
use App\Filament\Resources\SeoEntries\Pages\CreateSeoEntry;
use App\Filament\Resources\SeoEntries\Pages\EditSeoEntry;
use App\Filament\Resources\SeoEntries\Pages\ListSeoEntries;
use App\Models\User;
use App\View\CatalogDetails;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as SchemaView;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Zarządzanie nadpisaniami tytułów i opisów SEO dla stron publicznych i kart katalogu. */
class SeoEntryResource extends Resource
{
    protected static ?string $model = SeoEntry::class;

    protected static ?string $slug = 'seo';

    protected static ?string $modelLabel = 'wpis SEO';

    protected static ?string $pluralModelLabel = 'Metadane i mapa strony';

    protected static ?string $navigationLabel = 'Metadane i mapa strony';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlassCircle;

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'path';

    public static function canViewAny(): bool
    {
        return Gate::allows('manage-settings');
    }

    public static function canCreate(): bool
    {
        return Gate::allows('manage-settings');
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::allows('manage-settings');
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['path', 'title'];
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof SeoEntry) {
            return [];
        }

        return [
            'Tytuł' => Str::limit($record->title, 60),
            'Typ' => $record->kind === SeoEntry::KIND_CATALOG ? 'Karta katalogu' : 'Strona publiczna',
            'Wersja' => 'v'.$record->version,
        ];
    }

    /** @return Builder<SeoEntry> */
    public static function getEloquentQuery(): Builder
    {
        return SeoEntry::query()->with('updater');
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
                            Section::make('Zakres wpisu')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    Radio::make('kind')
                                        ->label('Typ adresu')
                                        ->options([
                                            SeoEntry::KIND_PAGE => 'Strona publiczna',
                                            SeoEntry::KIND_CATALOG => 'Karta katalogu',
                                        ])
                                        ->default(SeoEntry::KIND_PAGE)
                                        ->inline()
                                        ->required()
                                        ->live()
                                        ->disabled(fn (?SeoEntry $record): bool => $record !== null)
                                        ->dehydrated()
                                        ->afterStateUpdated(function (Set $set, ?SeoEntry $record): void {
                                            if ($record !== null) {
                                                return;
                                            }
                                            $set('path', null);
                                            $set('catalog_key', null);
                                        })
                                        ->columnSpanFull(),

                                    Select::make('path')
                                        ->label('Strona publiczna')
                                        ->options(SeoPageRegistry::options())
                                        ->searchable()
                                        ->live()
                                        ->required(fn (Get $get): bool => $get('kind') === SeoEntry::KIND_PAGE)
                                        ->visible(fn (Get $get): bool => $get('kind') === SeoEntry::KIND_PAGE)
                                        ->disabled(fn (?SeoEntry $record): bool => $record !== null)
                                        ->dehydrated()
                                        ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?SeoEntry $record): void {
                                            if ($record !== null || $state === null) {
                                                return;
                                            }
                                            $defaults = SeoPageRegistry::get($state);
                                            if ($defaults === null) {
                                                return;
                                            }
                                            if (blank($get('title'))) {
                                                $set('title', $defaults['title']);
                                            }
                                            if (blank($get('description'))) {
                                                $set('description', $defaults['description']);
                                            }
                                        })
                                        ->columnSpanFull(),

                                    Select::make('catalog_key')
                                        ->label('Karta katalogu')
                                        ->searchable()
                                        ->live()
                                        ->required(fn (Get $get): bool => $get('kind') === SeoEntry::KIND_CATALOG)
                                        ->visible(fn (Get $get): bool => $get('kind') === SeoEntry::KIND_CATALOG)
                                        ->disabled(fn (?SeoEntry $record): bool => $record !== null)
                                        ->dehydrated()
                                        ->helperText('Wpisz co najmniej 3 znaki nazwy lub pełne ID rekordu (np. FN0001).')
                                        ->getSearchResultsUsing(fn (string $search): array => self::searchCatalog($search))
                                        ->getOptionLabelUsing(fn (mixed $value): ?string => self::catalogLabel($value))
                                        ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?SeoEntry $record): void {
                                            if ($record !== null || $state === null) {
                                                return;
                                            }
                                            $defaults = self::defaultCatalogMetadata($state);
                                            if ($defaults === null) {
                                                return;
                                            }
                                            if (blank($get('title'))) {
                                                $set('title', $defaults['title']);
                                            }
                                            if (blank($get('description'))) {
                                                $set('description', $defaults['description']);
                                            }
                                        })
                                        ->columnSpanFull(),

                                    TextEntry::make('default_metadata_preview')
                                        ->label('Domyślny tytuł i opis z kodu lub katalogu')
                                        ->state(function (Get $get, ?SeoEntry $record): string {
                                            $defaults = self::resolveDefaults($get, $record);

                                            return $defaults === null
                                                ? 'Wybierz stronę lub rekord katalogu, aby zobaczyć domyślne metadane.'
                                                : "Tytuł: {$defaults['title']}\nOpis: {$defaults['description']}";
                                        })
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Metadane SEO')
                                ->columns(1)
                                ->schema([
                                    TextInput::make('title')
                                        ->label('Tytuł (<title> i og:title)')
                                        ->required()
                                        ->maxLength(160)
                                        ->live(onBlur: true)
                                        ->helperText('Maksymalnie 160 znaków; wyszukiwarki zwykle ucinają tytuł powyżej 60 znaków.'),

                                    Textarea::make('description')
                                        ->label('Opis (<meta name="description"> i og:description)')
                                        ->required()
                                        ->rows(3)
                                        ->maxLength(320)
                                        ->live(onBlur: true)
                                        ->helperText('Maksymalnie 320 znaków; wyszukiwarki zwykle ucinają opis powyżej 160 znaków.'),

                                    TextInput::make('reason')
                                        ->label('Powód zmiany')
                                        ->required()
                                        ->maxLength(255)
                                        ->helperText('Każda zmiana zapisuje nową wersję w historii i trafia do dziennika audytu.'),

                                    SchemaView::make('filament.seo.serp-preview')
                                        ->viewData(fn (Get $get, ?SeoEntry $record): array => self::serpPreviewData($get, $record))
                                        ->columnSpanFull(),
                                ]),
                        ]),

                    Section::make('Wersja i metadane')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('kind_badge')
                                ->label('Typ wpisu')
                                ->badge()
                                ->state(fn (Get $get, ?SeoEntry $record): string => ($record->kind ?? $get('kind')) === SeoEntry::KIND_CATALOG ? 'Karta katalogu' : 'Strona publiczna')
                                ->color(fn (Get $get, ?SeoEntry $record): string => ($record->kind ?? $get('kind')) === SeoEntry::KIND_CATALOG ? 'primary' : 'info'),

                            TextEntry::make('version_badge')
                                ->label('Wersja')
                                ->badge()
                                ->color('gray')
                                ->state(fn (?SeoEntry $record): string => $record !== null ? 'v'.$record->version : 'Nowy wpis'),

                            TextEntry::make('canonical_url_preview')
                                ->label('Adres kanoniczny')
                                ->state(fn (Get $get, ?SeoEntry $record): string => (string) self::serpPreviewData($get, $record)['canonicalUrl']),

                            TextEntry::make('updater_name')
                                ->label('Ostatnio zmienił')
                                ->state(fn (?SeoEntry $record): string => $record->updater->name ?? 'brak danych')
                                ->visible(fn (?SeoEntry $record): bool => $record !== null),

                            TextEntry::make('updated_at_display')
                                ->label('Ostatnia zmiana')
                                ->state(fn (?SeoEntry $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych')
                                ->visible(fn (?SeoEntry $record): bool => $record !== null),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('path')
                    ->label('Ścieżka')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('kind')
                    ->label('Typ')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === SeoEntry::KIND_CATALOG ? 'Karta katalogu' : 'Strona publiczna')
                    ->color(fn (string $state): string => $state === SeoEntry::KIND_CATALOG ? 'primary' : 'info'),
                TextColumn::make('title')
                    ->label('Tytuł')
                    ->limit(60)
                    ->searchable(),
                TextColumn::make('description')
                    ->label('Opis')
                    ->limit(80)
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('version')
                    ->label('Wersja')
                    ->badge()
                    ->sortable(),
                TextColumn::make('updater.name')
                    ->label('Zmienił')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label('Zmieniono')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('kind')
                    ->label('Typ')
                    ->options([
                        SeoEntry::KIND_PAGE => 'Strona publiczna',
                        SeoEntry::KIND_CATALOG => 'Karta katalogu',
                    ]),
            ])
            ->recordActions([
                EditAction::make()->label('Edytuj'),
            ]);
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?SeoEntry $existing = null): SeoEntry
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień administratora.');
        }

        try {
            return app(SaveSeoEntry::class)->handle(self::toDto($actor, $data, $existing));
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać metadanych SEO')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $prefixed['data.'.$key] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        }
    }

    /** @param array<string, mixed> $data */
    private static function toDto(User $actor, array $data, ?SeoEntry $existing = null): SaveSeoEntryData
    {
        $kind = $existing !== null ? $existing->kind : (string) ($data['kind'] ?? SeoEntry::KIND_PAGE);
        $path = null;
        $area = null;
        $legacyId = null;

        if ($kind === SeoEntry::KIND_PAGE) {
            $path = $existing !== null ? $existing->path : (is_string($data['path'] ?? null) ? $data['path'] : null);
        } elseif ($existing !== null) {
            $area = $existing->area;
            $legacyId = $existing->legacy_id;
            $path = $existing->path;
        } else {
            $catalogKey = is_string($data['catalog_key'] ?? null) ? $data['catalog_key'] : '';
            [$areaRaw, $legacyRaw] = array_pad(explode(':', $catalogKey, 2), 2, '');
            $area = Area::tryFrom($areaRaw);
            $legacyId = $legacyRaw !== '' ? $legacyRaw : null;
        }

        return new SaveSeoEntryData(
            actor: $actor,
            kind: $kind,
            path: $path,
            area: $area,
            legacyId: $legacyId,
            title: is_string($data['title'] ?? null) ? $data['title'] : '',
            description: is_string($data['description'] ?? null) ? $data['description'] : '',
            reason: is_string($data['reason'] ?? null) ? $data['reason'] : '',
        );
    }

    public static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSeoEntries::route('/'),
            'create' => CreateSeoEntry::route('/create'),
            'edit' => EditSeoEntry::route('/{record}/edit'),
        ];
    }

    /** @return array<string, string> */
    private static function searchCatalog(string $search): array
    {
        $results = [];
        foreach (app(Catalog::class)->search($search) as $entry) {
            $results["{$entry->area->value}:{$entry->id}"] = "{$entry->area->label()}: {$entry->id} ({$entry->name})";
        }

        return $results;
    }

    private static function catalogLabel(mixed $value): ?string
    {
        if (! is_string($value) || ! str_contains($value, ':')) {
            return null;
        }

        [$areaRaw, $id] = explode(':', $value, 2);
        $area = Area::tryFrom($areaRaw);
        if ($area === null || $id === '') {
            return null;
        }

        $entry = app(Catalog::class)->find($area, $id);

        return $entry !== null
            ? "{$entry->area->label()}: {$entry->id} ({$entry->name})"
            : "{$area->label()}: {$id}";
    }

    /** @return array{title: string, description: string, url: string}|null */
    private static function defaultCatalogMetadata(string $catalogKey): ?array
    {
        if (! str_contains($catalogKey, ':')) {
            return null;
        }

        [$areaRaw, $id] = explode(':', $catalogKey, 2);
        $area = Area::tryFrom($areaRaw);
        if ($area === null || $id === '') {
            return null;
        }

        $entry = app(Catalog::class)->find($area, $id);
        if ($entry === null) {
            return null;
        }

        $preview = CatalogDetails::preview($entry);

        return [
            'title' => $entry->name.' | Aikwarium',
            'description' => Str::limit($preview ?: $entry->name.': parametry i oferty sklepów akwarystycznych.', 160, '…', preserveWords: true),
            'url' => url('/katalog/'.$area->value.'/'.$id),
        ];
    }

    /** @return array{title: string, description: string, url: string}|null */
    private static function resolveDefaults(Get $get, ?SeoEntry $record): ?array
    {
        $kind = $record->kind ?? $get('kind');

        if ($kind === SeoEntry::KIND_PAGE) {
            $path = $record->path ?? (is_string($get('path')) ? $get('path') : null);
            if ($path === null) {
                return null;
            }
            $info = SeoPageRegistry::get($path);

            return $info === null ? null : [
                'title' => $info['title'],
                'description' => $info['description'],
                'url' => url($path),
            ];
        }

        if ($kind === SeoEntry::KIND_CATALOG) {
            $catalogKey = $record !== null && $record->area !== null && $record->legacy_id !== null
                ? "{$record->area->value}:{$record->legacy_id}"
                : (is_string($get('catalog_key')) ? $get('catalog_key') : '');

            return $catalogKey !== '' ? self::defaultCatalogMetadata($catalogKey) : null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function serpPreviewData(Get $get, ?SeoEntry $record): array
    {
        $defaults = self::resolveDefaults($get, $record);
        $rawTitle = is_string($get('title')) ? SaveSeoEntry::cleanText($get('title')) : ($record->title ?? '');
        $rawDescription = is_string($get('description')) ? SaveSeoEntry::cleanText($get('description')) : ($record->description ?? '');

        $effectiveTitle = $rawTitle !== '' ? $rawTitle : ($defaults['title'] ?? 'Aikwarium');
        $effectiveDescription = $rawDescription !== '' ? $rawDescription : ($defaults['description'] ?? 'Brak opisu strony.');

        $canonicalUrl = $record !== null
            ? url($record->path)
            : ($defaults['url'] ?? url('/'));

        $titleLength = mb_strlen($rawTitle);
        $descriptionLength = mb_strlen($rawDescription);

        return [
            'siteName' => 'Aikwarium',
            'canonicalUrl' => $canonicalUrl,
            'previewTitle' => Str::limit($effectiveTitle, 60, '…'),
            'previewDescription' => Str::limit($effectiveDescription, 160, '…'),
            'titleLength' => $titleLength,
            'descriptionLength' => $descriptionLength,
            'titleTooLong' => $titleLength > 60,
            'descriptionTooLong' => $descriptionLength > 160,
            'indexable' => (bool) config('seo.indexable'),
        ];
    }
}
