<?php

namespace App\Filament\Resources\Entries;

use App\Domain\KnowledgeBase\Actions\SaveCatalogEntry;
use App\Domain\KnowledgeBase\CatalogEntryValidator;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\SaveCatalogEntryData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Filament\Resources\Entries\Pages\ListEntries;
use App\Filament\Resources\Entries\Pages\ViewEntry;
use App\Filament\Resources\Entries\RelationManagers\PhotosRelationManager;
use App\Filament\Resources\Entries\RelationManagers\SpecsRelationManager;
use App\Filament\StatusBadges;
use App\Models\User;
use BackedEnum;
use DomainException;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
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

/** Rekordy aktywnej partii katalogu z tworzeniem, edycją, opisem, specyfikacjami i zdjęciami. */
class EntryResource extends Resource
{
    protected static ?string $model = Entry::class;

    protected static ?string $slug = 'baza-wiedzy';

    protected static ?string $modelLabel = 'rekord';

    protected static ?string $pluralModelLabel = 'Baza wiedzy';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 1;

    /** @var array<string, string> */
    private const FIELD_LABELS = [
        'id' => 'ID',
        'Nazwa polska' => 'Nazwa polska',
        'Nazwa łacińska' => 'Nazwa łacińska',
        'Region' => 'Region',
        'Wielkość' => 'Wielkość',
        'Temperatura' => 'Temperatura',
        'pH' => 'pH',
        'Temperament' => 'Temperament',
        'Strefa' => 'Strefa',
        'Typ' => 'Typ',
        'Trudność' => 'Trudność',
        'Kolor' => 'Kolor',
        'WielkośćAkwarium' => 'Wielkość akwarium',
        'TypAkwarium' => 'Typ akwarium',
        'CO2' => 'CO₂',
        'kategoria_glowna' => 'Kategoria główna',
        'rodzaj' => 'Rodzaj',
        'producent' => 'Producent',
        'Marka' => 'Marka',
        'produkt' => 'Produkt',
        'Poziom_doświadczenia' => 'Poziom doświadczenia',
        'Zdalne_sterowanie' => 'Zdalne sterowanie',
        'opis_krotki' => 'Krótki opis',
        'kategoria_zadania' => 'Kategoria zadania',
        'rodzaj_zadania' => 'Rodzaj zadania',
        'obszar' => 'Obszar',
        'opis' => 'Opis',
    ];

    public static function canViewAny(): bool
    {
        return Gate::forUser(self::actor())->allows('viewAny', Entry::class);
    }

    public static function canView(Model $record): bool
    {
        return Gate::forUser(self::actor())->allows('view', $record);
    }

    public static function canCreate(): bool
    {
        return Gate::forUser(self::actor())->allows('create', Entry::class);
    }

    public static function canEdit(Model $record): bool
    {
        return Gate::forUser(self::actor())->allows('update', $record);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['record.legacy_id', 'search_text'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return $record instanceof Entry ? $record->label() : '';
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof Entry) {
            return [];
        }

        return [
            'ID' => $record->record->legacy_id,
            'Obszar' => $record->record->area->label(),
        ];
    }

    /** @param Builder<Model> $query */
    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        $folded = Catalog::fold($search);
        $foldedPattern = '%'.addcslashes($folded, '%_\\').'%';
        $rawPattern = '%'.addcslashes(trim($search), '%_\\').'%';

        $query->where(function (Builder $q) use ($foldedPattern, $rawPattern): void {
            $q->where('search_text', 'like', $foldedPattern)
                ->orWhereHas('record', fn (Builder $recordQuery) => $recordQuery->where('legacy_id', 'like', $rawPattern));
        });
    }

    /** @return Builder<Entry> */
    public static function getEloquentQuery(): Builder
    {
        return Entry::query()->inActiveBatch()->with(['record', 'description']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Dane podstawowe')
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    Select::make('area')
                        ->label('Obszar katalogu')
                        ->options(collect(Area::cases())->mapWithKeys(fn (Area $a): array => [$a->value => $a->label()])->all())
                        ->default(Area::Fauna->value)
                        ->required()
                        ->live()
                        ->disabled(fn (?Entry $record): bool => $record !== null)
                        ->dehydrated(fn (?Entry $record): bool => $record === null),

                    TextInput::make('legacy_id')
                        ->label('Identyfikator rekordu')
                        ->helperText('Prefiks obszaru i cyfry, np. FN0201, FL0200, SP0120, CH0120, DK0001.')
                        ->required()
                        ->maxLength(64)
                        ->disabled(fn (?Entry $record): bool => $record !== null)
                        ->dehydrated(fn (?Entry $record): bool => $record === null),

                    TextInput::make('name_pl')
                        ->label('Nazwa polska')
                        ->maxLength(255)
                        ->required(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Fauna, Area::Flora], true))
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Fauna, Area::Flora], true)),

                    TextInput::make('name_latin')
                        ->label('Nazwa łacińska')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Fauna, Area::Flora], true)),

                    TextInput::make('product_name')
                        ->label('Nazwa produktu')
                        ->maxLength(255)
                        ->required(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Equipment, Area::Care, Area::Decorations], true))
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Equipment, Area::Care, Area::Decorations], true))
                        ->columnSpanFull(),
                ]),

            Section::make('Pasma tekstowe i atrybuty doboru')
                ->description('Wartości słownikowe używane przez silnik Doradcy.')
                ->columns(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    Select::make('fields.Typ')
                        ->label('Typ organizmu')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::FAUNA_TYPES))
                        ->placeholder('Wybierz')
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Fauna),

                    TextInput::make('fields.Region')
                        ->label('Region')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Fauna, Area::Flora], true)),

                    Select::make('fields.fauna_wielkosc')
                        ->label('Pasmo wielkości ryby')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::FISH_SIZES))
                        ->placeholder('Wybierz')
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Fauna),

                    Select::make('fields.Temperatura')
                        ->label('Pasmo temperatury')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::TEMPERATURES))
                        ->placeholder('Wybierz')
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Fauna),

                    Select::make('fields.pH')
                        ->label('Pasma pH')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::PH_BANDS))
                        ->multiple()
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Fauna),

                    Select::make('fields.Temperament')
                        ->label('Temperament')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::TEMPERAMENTS))
                        ->placeholder('Wybierz')
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Fauna),

                    Select::make('fields.fauna_strefa')
                        ->label('Strefa pływania')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::ZONES))
                        ->placeholder('Wybierz')
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Fauna),

                    TextInput::make('fields.flora_wielkosc')
                        ->label('Wielkość rośliny')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Flora),

                    TextInput::make('fields.Trudność')
                        ->label('Trudność uprawy')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Flora),

                    TextInput::make('fields.flora_strefa')
                        ->label('Strefa sadzenia')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Flora),

                    Select::make('fields.CO2')
                        ->label('CO₂')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::CO2_NEEDS))
                        ->placeholder('Wybierz')
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Flora),

                    TextInput::make('fields.Kolor')
                        ->label('Kolor')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Flora),

                    TextInput::make('fields.kategoria_glowna')
                        ->label('Kategoria główna')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Equipment),

                    TextInput::make('fields.equipment_rodzaj')
                        ->label('Rodzaj sprzętu')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Equipment),

                    TextInput::make('fields.kategoria_zadania')
                        ->label('Kategoria zadania')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Care),

                    TextInput::make('fields.rodzaj_zadania')
                        ->label('Rodzaj zadania')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Care),

                    TextInput::make('fields.obszar')
                        ->label('Obszar zastosowania')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Care),

                    TextInput::make('fields.producent')
                        ->label('Producent')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Equipment, Area::Care], true)),

                    TextInput::make('fields.Marka')
                        ->label('Marka')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Equipment, Area::Care], true)),

                    TextInput::make('fields.Poziom_doświadczenia')
                        ->label('Poziom doświadczenia')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Equipment),

                    TextInput::make('fields.Zdalne_sterowanie')
                        ->label('Zdalne sterowanie')
                        ->maxLength(255)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Equipment),

                    Select::make('fields.decoration_rodzaj')
                        ->label('Rodzaj dekoracji')
                        ->options(CatalogEntryValidator::options(Area::DECORATION_KINDS))
                        ->required(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Decorations)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Decorations),

                    Select::make('fields.WielkośćAkwarium')
                        ->label('Pasma wielkości akwarium')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::TANK_SIZES))
                        ->multiple()
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Fauna, Area::Flora, Area::Equipment], true)),

                    Select::make('fields.TypAkwarium')
                        ->label('Typy akwarium')
                        ->options(CatalogEntryValidator::options(CatalogEntryValidator::TANK_TYPES))
                        ->multiple()
                        ->visible(fn (Get $get, ?Entry $record): bool => in_array(self::resolveArea($get, $record), [Area::Fauna, Area::Flora, Area::Equipment], true)),

                    Textarea::make('fields.opis_krotki')
                        ->label('Krótki opis (kolumna tabeli)')
                        ->rows(3)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Equipment)
                        ->columnSpanFull(),

                    Textarea::make('fields.opis')
                        ->label('Opis produktu (kolumna tabeli)')
                        ->rows(3)
                        ->visible(fn (Get $get, ?Entry $record): bool => self::resolveArea($get, $record) === Area::Care)
                        ->columnSpanFull(),
                ]),

            Section::make('Opis redakcyjny')
                ->description('Ręcznie zredagowany opis nie jest nadpisywany kolejnymi importami.')
                ->columnSpanFull()
                ->schema([
                    Textarea::make('description_body')
                        ->label('Opis')
                        ->rows(6),
                    TextInput::make('description_source_ref')
                        ->label('Źródło opisu')
                        ->maxLength(500),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('position')
            ->columns([
                TextColumn::make('record.area')->label('Obszar')->badge()
                    ->formatStateUsing(fn (Area $state): string => $state->label())
                    ->color(fn (Area $state): string => StatusBadges::color($state))
                    ->icon(fn (Area $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('record.legacy_id')->label('ID')->searchable(),
                TextColumn::make('label')->label('Nazwa')->getStateUsing(fn (Entry $r): string => $r->label())
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('search_text', 'like', '%'.addcslashes(Catalog::fold($search), '%_\\').'%')),
                TextColumn::make('name_latin')->label('Nazwa łacińska')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('has_description')->label('Opis')->boolean()->getStateUsing(fn (Entry $r): bool => $r->description !== null),
                TextColumn::make('photos_count')->label('Zdjęcia')
                    ->counts('photos')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('area')->label('Obszar')
                    ->options(collect(Area::cases())->mapWithKeys(fn (Area $a): array => [$a->value => $a->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when($data['value'] ?? null, fn ($q, $area) => $q->whereHas('record', fn ($r) => $r->where('area', $area)))),
                TernaryFilter::make('description')->label('Opis')->placeholder('Wszystkie')->trueLabel('Z opisem')->falseLabel('Bez opisu')
                    ->queries(true: fn (Builder $q) => $q->whereHas('description'), false: fn (Builder $q) => $q->whereDoesntHave('description'), blank: fn (Builder $q) => $q),
                TernaryFilter::make('photo')->label('Zdjęcie zweryfikowane')->placeholder('Wszystkie')->trueLabel('Tak')->falseLabel('Nie')
                    ->queries(true: fn (Builder $q) => $q->whereHas('photos', fn ($p) => $p->where('verified', true)), false: fn (Builder $q) => $q->whereDoesntHave('photos', fn ($p) => $p->where('verified', true)), blank: fn (Builder $q) => $q),
            ])
            ->recordActions([
                ViewAction::make()->label('Szczegóły'),
                EditAction::make()->label('Edytuj'),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Grid::make(1)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Section::make('Opis rekordu')
                                ->schema([
                                    TextEntry::make('description.body')
                                        ->label('Opis')
                                        ->placeholder('Brak opisu'),
                                    TextEntry::make('description.source_ref')
                                        ->label('Źródło opisu')
                                        ->placeholder('brak danych'),
                                ]),
                            Section::make('Rejestr pochodzenia zasobów')
                                ->schema([
                                    TextEntry::make('assets')
                                        ->hiddenLabel()
                                        ->bulleted()
                                        ->state(fn (Entry $record): array => collect(app(Catalog::class)->visualAssets($record->batch_id)[$record->record->legacy_id] ?? [])
                                            ->map(fn (array $asset, string $kind): string => implode(' · ', [
                                                $kind === 'alpha' ? 'Karta alfa' : 'Bryła GLB',
                                                $asset['url'],
                                                $asset['author'],
                                                $asset['source'],
                                                $asset['licence'],
                                                $asset['attributionRequired'] ? 'Wymagany podpis' : 'Podpis opcjonalny',
                                                $asset['scaleCm'] === null ? 'Skala: brak danych' : $asset['scaleCm'].' cm',
                                            ]))
                                            ->values()
                                            ->all())
                                        ->placeholder('Brak zasobów'),
                                ]),
                            Section::make('Atrybuty (wartości z pliku)')
                                ->schema([
                                    KeyValueEntry::make('fields')
                                        ->hiddenLabel()
                                        ->keyLabel('Atrybut')
                                        ->valueLabel('Wartość')
                                        ->getStateUsing(fn (Entry $record): array => self::formatFields($record->fields)),
                                ]),
                        ]),
                    Section::make('Metadane rekordu')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('record.area')
                                ->label('Obszar')
                                ->badge()
                                ->formatStateUsing(fn (Area $state): string => $state->label())
                                ->color(fn (Area $state): string => StatusBadges::color($state))
                                ->icon(fn (Area $state): ?Heroicon => StatusBadges::icon($state)),
                            TextEntry::make('record.legacy_id')->label('ID'),
                            TextEntry::make('label')->label('Nazwa')->getStateUsing(fn (Entry $r): string => $r->label()),
                            TextEntry::make('name_latin')->label('Nazwa łacińska')->placeholder('brak danych'),
                            TextEntry::make('photos_count')
                                ->label('Liczba zdjęć')
                                ->state(fn (Entry $record): int => $record->photos()->count()),
                        ]),
                ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function saveFromForm(array $data, ?Entry $existing = null): Entry
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień do redakcji bazy wiedzy.');
        }

        $dto = self::toDto($data, $existing);

        try {
            return app(SaveCatalogEntry::class)->handle($actor, $dto, $existing);
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać rekordu')
                ->body(collect($e->errors())->flatten()->unique()->implode(' '))
                ->send();

            $prefixed = [];
            foreach ($e->errors() as $key => $messages) {
                $mappedKey = self::mapErrorKey($dto->area, $key);
                $prefixed['data.'.$mappedKey] = $messages;
            }

            throw ValidationException::withMessages($prefixed);
        } catch (DomainException $e) {
            Notification::make()
                ->danger()
                ->title($e->getMessage())
                ->send();

            throw ValidationException::withMessages(['data.legacy_id' => [$e->getMessage()]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function formDataFromEntry(Entry $entry): array
    {
        $area = $entry->record->area;
        $raw = $entry->fields;
        $fields = [
            'Typ' => $raw['Typ'] ?? null,
            'Region' => $raw['Region'] ?? null,
            'fauna_wielkosc' => $area === Area::Fauna ? ($raw['Wielkość'] ?? null) : null,
            'Temperatura' => $raw['Temperatura'] ?? null,
            'pH' => self::splitMulti($raw['pH'] ?? null),
            'Temperament' => $raw['Temperament'] ?? null,
            'fauna_strefa' => $area === Area::Fauna ? ($raw['Strefa'] ?? null) : null,
            'flora_wielkosc' => $area === Area::Flora ? ($raw['Wielkość'] ?? null) : null,
            'Trudność' => $raw['Trudność'] ?? null,
            'flora_strefa' => $area === Area::Flora ? ($raw['Strefa'] ?? null) : null,
            'CO2' => $raw['CO2'] ?? null,
            'Kolor' => $raw['Kolor'] ?? null,
            'kategoria_glowna' => $raw['kategoria_glowna'] ?? null,
            'equipment_rodzaj' => $area === Area::Equipment ? ($raw['rodzaj'] ?? null) : null,
            'kategoria_zadania' => $raw['kategoria_zadania'] ?? null,
            'rodzaj_zadania' => $raw['rodzaj_zadania'] ?? null,
            'obszar' => $raw['obszar'] ?? null,
            'producent' => $raw['producent'] ?? null,
            'Marka' => $raw['Marka'] ?? null,
            'Poziom_doświadczenia' => $raw['Poziom_doświadczenia'] ?? null,
            'Zdalne_sterowanie' => $raw['Zdalne_sterowanie'] ?? null,
            'decoration_rodzaj' => $area === Area::Decorations ? ($raw['rodzaj'] ?? null) : null,
            'WielkośćAkwarium' => self::splitMulti($raw['WielkośćAkwarium'] ?? null),
            'TypAkwarium' => self::splitMulti($raw['TypAkwarium'] ?? null),
            'opis_krotki' => $raw['opis_krotki'] ?? null,
            'opis' => $raw['opis'] ?? null,
        ];

        return [
            'area' => $area->value,
            'legacy_id' => $entry->record->legacy_id,
            'name_pl' => $entry->name_pl,
            'name_latin' => $entry->name_latin,
            'product_name' => $entry->product_name,
            'fields' => $fields,
            'description_body' => $entry->description?->body,
            'description_source_ref' => $entry->description?->source_ref,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function toDto(array $data, ?Entry $existing = null): SaveCatalogEntryData
    {
        $rawArea = $data['area'] ?? Area::Fauna->value;
        $area = $existing !== null
            ? $existing->record->area
            : ($rawArea instanceof Area ? $rawArea : Area::from((string) $rawArea));

        $legacyId = $existing !== null
            ? $existing->record->legacy_id
            : (is_string($data['legacy_id'] ?? null) ? $data['legacy_id'] : '');

        $rawFields = is_array($data['fields'] ?? null) ? $data['fields'] : [];
        /** @var array<string, string|list<string>|null> $fields */
        $fields = [];

        foreach ($area->headers() as $header) {
            if ($header === 'id') {
                continue;
            }
            $sourceKey = match (true) {
                $header === 'Wielkość' && $area === Area::Fauna => 'fauna_wielkosc',
                $header === 'Wielkość' && $area === Area::Flora => 'flora_wielkosc',
                $header === 'Strefa' && $area === Area::Fauna => 'fauna_strefa',
                $header === 'Strefa' && $area === Area::Flora => 'flora_strefa',
                $header === 'rodzaj' && $area === Area::Equipment => 'equipment_rodzaj',
                $header === 'rodzaj' && $area === Area::Decorations => 'decoration_rodzaj',
                default => $header,
            };

            $value = $rawFields[$sourceKey] ?? ($rawFields[$header] ?? null);
            if (is_array($value)) {
                $fields[$header] = array_values(array_filter(
                    array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $value),
                    static fn (string $v): bool => trim($v) !== '',
                ));
            } elseif (is_string($value)) {
                $fields[$header] = $value;
            } else {
                $fields[$header] = null;
            }
        }

        return new SaveCatalogEntryData(
            area: $area,
            legacyId: $legacyId,
            namePl: is_string($data['name_pl'] ?? null) ? $data['name_pl'] : null,
            nameLatin: is_string($data['name_latin'] ?? null) ? $data['name_latin'] : null,
            productName: is_string($data['product_name'] ?? null) ? $data['product_name'] : null,
            fields: $fields,
            descriptionBody: is_string($data['description_body'] ?? null) ? $data['description_body'] : null,
            descriptionSourceRef: is_string($data['description_source_ref'] ?? null) ? $data['description_source_ref'] : null,
        );
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    public static function formatFields(array $fields): array
    {
        $formatted = [];
        foreach ($fields as $key => $value) {
            $label = self::FIELD_LABELS[$key] ?? Str::ucfirst(str_replace('_', ' ', $key));
            $formatted[$label] = $value;
        }

        return $formatted;
    }

    public static function getRelations(): array
    {
        return [
            SpecsRelationManager::class,
            PhotosRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEntries::route('/'),
            'create' => CreateEntry::route('/create'),
            'view' => ViewEntry::route('/{record}'),
            'edit' => EditEntry::route('/{record}/edit'),
        ];
    }

    private static function actor(): ?User
    {
        $user = Filament::auth()->user() ?? auth()->user();

        return $user instanceof User ? $user : null;
    }

    private static function resolveArea(Get $get, ?Entry $record): Area
    {
        if ($record !== null) {
            return $record->record->area;
        }

        $value = $get('area');
        if ($value instanceof Area) {
            return $value;
        }

        return is_string($value) ? (Area::tryFrom($value) ?? Area::Fauna) : Area::Fauna;
    }

    /** @return list<string> */
    private static function splitMulti(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(';', $raw)),
            static fn (string $token): bool => $token !== '',
        ));
    }

    private static function mapErrorKey(Area $area, string $key): string
    {
        return match (true) {
            $key === 'fields.Wielkość' && $area === Area::Fauna => 'fields.fauna_wielkosc',
            $key === 'fields.Wielkość' && $area === Area::Flora => 'fields.flora_wielkosc',
            $key === 'fields.Strefa' && $area === Area::Fauna => 'fields.fauna_strefa',
            $key === 'fields.Strefa' && $area === Area::Flora => 'fields.flora_strefa',
            $key === 'fields.rodzaj' && $area === Area::Equipment => 'fields.equipment_rodzaj',
            $key === 'fields.rodzaj' && $area === Area::Decorations => 'fields.decoration_rodzaj',
            default => $key,
        };
    }
}
