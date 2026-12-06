<?php

namespace App\Filament\Resources\Entries;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Filament\Resources\Entries\Pages\ListEntries;
use App\Filament\Resources\Entries\Pages\ViewEntry;
use App\Filament\Resources\Entries\RelationManagers\PhotosRelationManager;
use App\Filament\StatusBadges;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use UnitEnum;

/** Rekordy aktywnej partii katalogu. Edycja atrybutów poza zakresem (zmiana danych = nowy import). */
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
        return Gate::allows('manage-knowledge');
    }

    public static function canView(Model $record): bool
    {
        return Gate::allows('manage-knowledge');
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
            ->recordActions([ViewAction::make()->label('Szczegóły')->authorize('manage-knowledge')]);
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
        return [PhotosRelationManager::class];
    }

    public static function getPages(): array
    {
        return ['index' => ListEntries::route('/'), 'view' => ViewEntry::route('/{record}')];
    }
}
