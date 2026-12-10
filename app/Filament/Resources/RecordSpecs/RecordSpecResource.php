<?php

namespace App\Filament\Resources\RecordSpecs;

use App\Domain\KnowledgeBase\Actions\SaveRecordSpec;
use App\Domain\KnowledgeBase\Actions\VerifyRecordSpec;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\SaveRecordSpecData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SpecSourceKind;
use App\Domain\KnowledgeBase\RecordSpecValidator;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Filament\Resources\RecordSpecs\Pages\CreateRecordSpec;
use App\Filament\Resources\RecordSpecs\Pages\EditRecordSpec;
use App\Filament\Resources\RecordSpecs\Pages\ListRecordSpecs;
use App\Filament\StatusBadges;
use App\Models\User;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/** Panel redakcji pól strukturalnych bazy wiedzy (szkice, weryfikacja, wyłączenia po imporcie). */
class RecordSpecResource extends Resource
{
    protected static ?string $model = RecordSpec::class;

    protected static ?string $slug = 'specyfikacje';

    protected static ?string $modelLabel = 'specyfikacja';

    protected static ?string $pluralModelLabel = 'Redakcja specyfikacji';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static ?int $navigationSort = 4;

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Szkice i wyłączone specyfikacje';

    public static function getNavigationBadge(): ?string
    {
        $count = RecordSpec::query()
            ->whereIn('status', [RecordSpecStatus::Draft->value, RecordSpecStatus::Disabled->value])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        $hasDisabled = RecordSpec::query()
            ->where('status', RecordSpecStatus::Disabled->value)
            ->exists();

        return $hasDisabled ? 'danger' : 'warning';
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['ean', 'record.legacy_id'];
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        if (! $record instanceof RecordSpec) {
            return '';
        }

        $name = $record->record->activeEntry?->label();

        return $name !== null
            ? "{$record->record->legacy_id}: {$name}"
            : $record->record->legacy_id;
    }

    /** @return array<string, string> */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof RecordSpec) {
            return [];
        }

        return [
            'Obszar' => $record->record->area->label(),
            'Stan' => $record->status->label(),
            'EAN' => $record->ean ?? 'brak danych',
        ];
    }

    /** @return Builder<RecordSpec> */
    public static function getEloquentQuery(): Builder
    {
        return RecordSpec::query()->with(['record.activeEntry.description', 'verifier']);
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
                            Section::make('Rekord katalogu i źródło')
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    Select::make('record_id')
                                        ->label('Rekord katalogu')
                                        ->required()
                                        ->searchable()
                                        ->live()
                                        ->disabled(fn (?RecordSpec $record): bool => $record !== null)
                                        ->dehydrated(fn (?RecordSpec $record): bool => $record === null)
                                        ->getSearchResultsUsing(fn (string $search): array => self::searchRecords($search))
                                        ->getOptionLabelUsing(fn (mixed $value): ?string => self::recordLabel($value))
                                        ->columnSpanFull(),

                                    TextEntry::make('active_description')
                                        ->label('Aktywny opis rekordu (źródło do cytowania)')
                                        ->state(fn (Get $get, ?RecordSpec $record): string => self::activeDescriptionPreview($get, $record))
                                        ->visible(fn (Get $get, ?RecordSpec $record): bool => self::resolveRecord($get, $record) !== null)
                                        ->columnSpanFull(),

                                    Select::make('source_kind')
                                        ->label('Rodzaj źródła')
                                        ->required()
                                        ->live()
                                        ->options(fn (Get $get, ?RecordSpec $record): array => self::sourceOptions(self::resolveArea($get, $record))),

                                    TextInput::make('ean')
                                        ->label('Kod EAN (opcjonalny)')
                                        ->maxLength(32)
                                        ->helperText('Od 8 do 14 cyfr z opakowania produktu.'),

                                    Select::make('attributes.water_type')
                                        ->label('Rodzaj wody')
                                        ->options(RecordSpecValidator::WATER_TYPES)
                                        ->placeholder('Nie określono')
                                        ->visible(fn (Get $get, ?RecordSpec $record): bool => in_array(self::resolveArea($get, $record), [Area::Care, Area::Equipment], true)),

                                    TextInput::make('source_ref')
                                        ->label('Referencja źródła')
                                        ->maxLength(500)
                                        ->required(fn (Get $get): bool => in_array($get('source_kind'), [
                                            SpecSourceKind::ManufacturerLabel->value,
                                            SpecSourceKind::Literature->value,
                                        ], true))
                                        ->helperText('Wymagane dla etykiety producenta (producent i nazwa karty) oraz literatury (publikacja lub stały odnośnik).')
                                        ->columnSpanFull(),

                                    Textarea::make('evidence_quote')
                                        ->label('Cytat potwierdzający')
                                        ->required()
                                        ->rows(4)
                                        ->maxLength(2000)
                                        ->helperText('Dla źródła „Katalog Aikwarium” cytat musi dosłownie występować w aktywnym opisie rekordu.')
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Parametry preparatu')
                                ->description('Pola z etykiety lub opisu katalogowego. Zapis tworzy szkic do weryfikacji.')
                                ->visible(fn (Get $get, ?RecordSpec $record): bool => self::resolveArea($get, $record) === Area::Care)
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    Select::make('attributes.parameter')
                                        ->label('Parametr wody')
                                        ->options(RecordSpecValidator::CARE_PARAMETERS)
                                        ->placeholder('Brak / nie dotyczy'),

                                    Select::make('attributes.direction')
                                        ->label('Kierunek działania')
                                        ->options(RecordSpecValidator::CARE_DIRECTIONS)
                                        ->placeholder('Wybierz'),

                                    TextInput::make('attributes.dose_amount')
                                        ->label('Dawka z etykiety')
                                        ->numeric()
                                        ->step('any'),

                                    Select::make('attributes.unit')
                                        ->label('Jednostka')
                                        ->options(RecordSpecValidator::CARE_UNITS)
                                        ->placeholder('Wybierz'),

                                    TextInput::make('attributes.dose_per_liters')
                                        ->label('Na ile litrów')
                                        ->numeric()
                                        ->step('any')
                                        ->helperText('Pozostaw puste dla stałej porcji (np. karmy).'),

                                    TextInput::make('attributes.package_amount')
                                        ->label('Pojemność / masa opakowania')
                                        ->numeric()
                                        ->step('any'),

                                    TextInput::make('attributes.interval_days')
                                        ->label('Interwał podawania (dni)')
                                        ->integer()
                                        ->minValue(1)
                                        ->maxValue(3650)
                                        ->helperText('Opcjonalny odstęp w dniach wynikający z etykiety (1-3650).'),

                                    Repeater::make('attributes.packages')
                                        ->label('Warianty opakowań (EAN)')
                                        ->addActionLabel('Dodaj wariant opakowania')
                                        ->defaultItems(0)
                                        ->maxItems(20)
                                        ->columns(['default' => 1, 'sm' => 2])
                                        ->columnSpanFull()
                                        ->schema([
                                            TextInput::make('label')
                                                ->label('Etykieta wariantu')
                                                ->required()
                                                ->maxLength(100),
                                            TextInput::make('ean')
                                                ->label('Kod EAN')
                                                ->required()
                                                ->maxLength(32)
                                                ->helperText('8-14 cyfr (z zachowaniem wiodących zer).'),
                                            TextInput::make('package_amount')
                                                ->label('Pojemność / masa')
                                                ->required()
                                                ->numeric()
                                                ->step('any'),
                                            Select::make('unit')
                                                ->label('Jednostka')
                                                ->required()
                                                ->options(RecordSpecValidator::CARE_UNITS),
                                        ]),

                                    Repeater::make('attributes.contraindications')
                                        ->label('Przeciwwskazania (każde z cytatem)')
                                        ->addActionLabel('Dodaj przeciwwskazanie')
                                        ->defaultItems(0)
                                        ->columns(['default' => 1, 'sm' => 2])
                                        ->columnSpanFull()
                                        ->schema([
                                            Select::make('target')
                                                ->label('Dotyczy')
                                                ->options(RecordSpecValidator::CONTRAINDICATIONS)
                                                ->required(),
                                            Textarea::make('quote')
                                                ->label('Cytat potwierdzający przeciwwskazanie')
                                                ->required()
                                                ->rows(2)
                                                ->maxLength(500),
                                        ]),
                                ]),

                            Section::make('Zakresy parametrów wody gatunku')
                                ->description('Zakresy min-max potwierdzone cytatem z opisu lub literatury.')
                                ->visible(fn (Get $get, ?RecordSpec $record): bool => self::resolveArea($get, $record) === Area::Fauna)
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema(self::faunaRangeFields()),

                            Section::make('Dane gatunku')
                                ->visible(fn (Get $get, ?RecordSpec $record): bool => self::resolveArea($get, $record) === Area::Fauna)
                                ->columns(2)
                                ->schema([
                                    TextInput::make('attributes.litraz_min')->label('Minimalny litraż (l)')->numeric()->step('any'),
                                    TextInput::make('attributes.wielkosc_cm')->label('Wielkość dorosłej ryby (cm)')->numeric()->step('any'),
                                    TextInput::make('attributes.grupa_min')->label('Minimalna grupa (szt.)')->integer()->minValue(1),
                                    Select::make('attributes.dieta')->label('Dieta')->options(RecordSpecValidator::FAUNA_DIETS)->placeholder('Nie określono'),
                                ]),

                            Section::make('Parametry sprzętu')
                                ->description('Opcjonalne dane techniczne z etykiety lub opisu.')
                                ->visible(fn (Get $get, ?RecordSpec $record): bool => self::resolveArea($get, $record) === Area::Equipment)
                                ->columns(['default' => 1, 'sm' => 2])
                                ->schema([
                                    TextInput::make('attributes.power_w')
                                        ->label('Moc (W)')
                                        ->numeric()
                                        ->step('any'),
                                    TextInput::make('attributes.flow_l_h')
                                        ->label('Wydajność (l/h)')
                                        ->numeric()
                                        ->step('any'),
                                ]),
                        ]),

                    Section::make('Stan i weryfikacja')
                        ->columnSpan(['default' => 1, 'lg' => 1])
                        ->schema([
                            TextEntry::make('status_label')
                                ->label('Stan')
                                ->badge()
                                ->state(fn (?RecordSpec $record): string => $record?->status->label() ?? RecordSpecStatus::Draft->label())
                                ->color(fn (?RecordSpec $record): string => StatusBadges::color($record->status ?? RecordSpecStatus::Draft))
                                ->icon(fn (?RecordSpec $record): ?Heroicon => StatusBadges::icon($record->status ?? RecordSpecStatus::Draft)),
                            TextEntry::make('verified_info')
                                ->label('Weryfikacja')
                                ->state(fn (?RecordSpec $record): string => $record?->verified_at !== null
                                    ? ($record->verifier->name ?? 'brak danych').' ('.$record->verified_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i').')'
                                    : 'Niezweryfikowane'),
                            TextEntry::make('disabled_reason_info')
                                ->label('Powód wyłączenia')
                                ->state(fn (?RecordSpec $record): string => $record->disabled_reason ?? 'brak danych')
                                ->visible(fn (?RecordSpec $record): bool => $record !== null && $record->disabled_reason !== null),
                            TextEntry::make('updated_at_display')
                                ->label('Ostatnia zmiana')
                                ->state(fn (?RecordSpec $record): string => $record !== null
                                    ? $record->updated_at->timezone((string) config('app.display_timezone'))->format('d.m.Y H:i')
                                    : 'brak danych')
                                ->visible(fn (?RecordSpec $record): bool => $record !== null),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('record.area')
                    ->label('Obszar')
                    ->badge()
                    ->formatStateUsing(fn (Area $state): string => $state->label())
                    ->color(fn (Area $state): string => StatusBadges::color($state))
                    ->icon(fn (Area $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('record.legacy_id')
                    ->label('ID')
                    ->searchable(),
                TextColumn::make('record_name')
                    ->label('Nazwa rekordu')
                    ->state(fn (RecordSpec $r): string => $r->record->activeEntry?->label() ?? $r->record->legacy_id),
                TextColumn::make('status')
                    ->label('Stan')
                    ->badge()
                    ->formatStateUsing(fn (RecordSpecStatus $state): string => $state->label())
                    ->color(fn (RecordSpecStatus $state): string => StatusBadges::color($state))
                    ->icon(fn (RecordSpecStatus $state): ?Heroicon => StatusBadges::icon($state)),
                TextColumn::make('source_kind')
                    ->label('Źródło')
                    ->formatStateUsing(fn (SpecSourceKind $state): string => $state->label())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ean')
                    ->label('EAN')
                    ->placeholder('brak danych')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('verifier.name')
                    ->label('Zweryfikował')
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('verified_at')
                    ->label('Data weryfikacji')
                    ->dateTime()
                    ->timezone((string) config('app.display_timezone'))
                    ->placeholder('brak danych')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('disabled_reason')
                    ->label('Powód wyłączenia')
                    ->placeholder('brak danych')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Stan')
                    ->options([
                        RecordSpecStatus::Draft->value => RecordSpecStatus::Draft->label(),
                        RecordSpecStatus::Verified->value => RecordSpecStatus::Verified->label(),
                        RecordSpecStatus::Disabled->value => RecordSpecStatus::Disabled->label(),
                    ]),
                SelectFilter::make('area')
                    ->label('Obszar')
                    ->options(collect(Area::cases())->mapWithKeys(fn (Area $a): array => [$a->value => $a->label()])->all())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn ($q, $area) => $q->whereHas('record', fn ($r) => $r->where('area', $area)),
                    )),
                SelectFilter::make('source_kind')
                    ->label('Źródło')
                    ->options(collect(SpecSourceKind::cases())->mapWithKeys(fn (SpecSourceKind $s): array => [$s->value => $s->label()])->all()),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()->label('Edytuj'),
                    self::verifyAction(),
                ])->label('Akcje'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('verifySelected')
                        ->label('Zweryfikuj zaznaczone')
                        ->icon(Heroicon::OutlinedCheckBadge)
                        ->color('success')
                        ->authorize('manage-knowledge')
                        ->requiresConfirmation()
                        ->modalHeading('Zweryfikuj zaznaczone specyfikacje')
                        ->modalDescription('Wszystkie zaznaczone niezweryfikowane specyfikacje spełniające reguły źródła i cytatu zostaną oznaczone jako zweryfikowane.')
                        ->modalSubmitActionLabel('Zweryfikuj')
                        ->action(function (Collection $records, BulkAction $action): void {
                            $actor = self::actor();
                            if ($actor === null) {
                                $action->failureNotificationTitle('Brak uprawnień.')->failure();
                                $action->halt();

                                return;
                            }

                            $verified = 0;
                            $errors = [];

                            foreach ($records as $record) {
                                if (! $record instanceof RecordSpec || $record->status === RecordSpecStatus::Verified) {
                                    continue;
                                }

                                try {
                                    app(VerifyRecordSpec::class)->handle($actor, $record);
                                    $verified++;
                                } catch (ValidationException $e) {
                                    $firstError = (string) collect($e->errors())->flatten()->first();
                                    $errors[] = $record->record->legacy_id.': '.$firstError;
                                } catch (AuthorizationException $e) {
                                    $errors[] = $record->record->legacy_id.': '.$e->getMessage();
                                }
                            }

                            if ($verified > 0) {
                                Notification::make()
                                    ->success()
                                    ->title("Zweryfikowano specyfikacji: {$verified}")
                                    ->send();
                            }

                            if ($errors !== []) {
                                Notification::make()
                                    ->warning()
                                    ->title('Część specyfikacji nie przeszła weryfikacji')
                                    ->body(implode(' ', array_slice($errors, 0, 5)))
                                    ->send();
                            }
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    public static function verifyAction(?Closure $after = null): Action
    {
        return Action::make('verify')
            ->label('Zweryfikuj')
            ->icon(Heroicon::OutlinedCheckBadge)
            ->color('success')
            ->visible(function (RecordSpec $record): bool {
                $actor = self::actor();

                return $record->status !== RecordSpecStatus::Verified
                    && $actor !== null
                    && Gate::forUser($actor)->allows('verify', $record);
            })
            ->requiresConfirmation()
            ->modalHeading('Zweryfikuj specyfikację')
            ->modalDescription('Po weryfikacji dane strukturalne trafią do kontraktu odczytu. Potwierdź zgodność z podanym źródłem i cytatem.')
            ->modalSubmitActionLabel('Zweryfikuj')
            ->action(function (RecordSpec $record, Action $action) use ($after): void {
                $actor = self::actor();
                if ($actor === null) {
                    $action->failureNotificationTitle('Brak uprawnień.')->failure();
                    $action->halt();
                } else {
                    try {
                        app(VerifyRecordSpec::class)->handle($actor, $record);
                    } catch (ValidationException $e) {
                        $message = collect($e->errors())->flatten()->unique()->implode(' ');
                        Notification::make()->danger()->title($message)->send();
                        $action->failureNotificationTitle($message)->failure();
                        $action->halt();
                    } catch (AuthorizationException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                        $action->failureNotificationTitle($e->getMessage())->failure();
                        $action->halt();
                    }

                    if ($after !== null) {
                        $after($record);
                    }

                    $action->success();
                }
            })
            ->successNotificationTitle('Specyfikacja została zweryfikowana');
    }

    /** @param array<string, mixed> $data */
    public static function saveFromForm(array $data, ?RecordSpec $existing = null): RecordSpec
    {
        $actor = self::actor();
        if ($actor === null) {
            throw new AuthorizationException('Brak uprawnień administratora.');
        }

        try {
            return app(SaveRecordSpec::class)->handle($actor, self::toDto($data, $existing));
        } catch (ValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Nie udało się zapisać specyfikacji')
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
    public static function toDto(array $data, ?RecordSpec $existing = null): SaveRecordSpecData
    {
        $recordId = $existing !== null ? $existing->record_id : (int) ($data['record_id'] ?? 0);
        $record = $existing !== null ? $existing->record : Record::query()->find($recordId);
        $rawSource = $data['source_kind'] ?? SpecSourceKind::CatalogQuote->value;
        $sourceKind = $rawSource instanceof SpecSourceKind
            ? $rawSource
            : SpecSourceKind::from((string) $rawSource);

        $rawAttributes = is_array($data['attributes'] ?? null) ? $data['attributes'] : [];
        $attributes = self::extractAreaAttributes($record?->area, $rawAttributes);

        return new SaveRecordSpecData(
            recordId: $recordId,
            sourceKind: $sourceKind,
            sourceRef: self::nullableString($data['source_ref'] ?? null),
            evidenceQuote: is_string($data['evidence_quote'] ?? null) ? $data['evidence_quote'] : '',
            ean: self::nullableString($data['ean'] ?? null),
            attributes: $attributes,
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
            'index' => ListRecordSpecs::route('/'),
            'create' => CreateRecordSpec::route('/create'),
            'edit' => EditRecordSpec::route('/{record}/edit'),
        ];
    }

    /** @return list<TextInput> */
    private static function faunaRangeFields(): array
    {
        $fields = [];
        foreach (RecordSpecValidator::FAUNA_PARAMETERS as $param => $label) {
            $fields[] = TextInput::make("attributes.{$param}.min")
                ->label("{$label} (min)")
                ->numeric()
                ->step('any');
            $fields[] = TextInput::make("attributes.{$param}.max")
                ->label("{$label} (maks.)")
                ->numeric()
                ->step('any');
        }

        return $fields;
    }

    /** @return array<int, string> */
    private static function searchRecords(string $search): array
    {
        $needle = Catalog::fold($search);
        if (mb_strlen($needle) < 2) {
            return [];
        }

        return Entry::query()
            ->inActiveBatch()
            ->with('record')
            ->whereDoesntHave('spec')
            ->where(fn ($q) => $q
                ->where('search_text', 'like', '%'.addcslashes($needle, '%_\\').'%')
                ->orWhereHas('record', fn ($r) => $r->whereRaw('lower(legacy_id) like ?', ['%'.addcslashes(trim($needle), '%_\\').'%'])))
            ->orderBy('id')
            ->limit(25)
            ->get()
            ->mapWithKeys(fn (Entry $entry): array => [
                $entry->record_id => "{$entry->record->area->label()}: {$entry->record->legacy_id} ({$entry->label()})",
            ])
            ->all();
    }

    private static function recordLabel(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }
        $record = Record::query()->with('activeEntry')->find((int) $value);
        if ($record === null) {
            return null;
        }
        $name = $record->activeEntry?->label();

        return $name !== null
            ? "{$record->area->label()}: {$record->legacy_id} ({$name})"
            : "{$record->area->label()}: {$record->legacy_id}";
    }

    private static function resolveRecord(Get $get, ?RecordSpec $record): ?Record
    {
        if ($record !== null) {
            return $record->record;
        }

        $recordId = $get('record_id');

        return is_numeric($recordId)
            ? Record::query()->with(['activeEntry.description', 'description'])->find((int) $recordId)
            : null;
    }

    private static function resolveArea(Get $get, ?RecordSpec $record): ?Area
    {
        return self::resolveRecord($get, $record)?->area;
    }

    private static function activeDescriptionPreview(Get $get, ?RecordSpec $record): string
    {
        $resolved = self::resolveRecord($get, $record);
        $entry = $resolved?->activeEntry;
        if ($entry === null) {
            return 'Brak aktywnego wpisu rekordu w bieżącej partii katalogu.';
        }

        $texts = RecordSpecValidator::activeDescriptionTexts($entry);

        return $texts === [] ? 'Brak opisu dla tego rekordu.' : implode("\n\n", $texts);
    }

    /** @return array<string, string> */
    private static function sourceOptions(?Area $area): array
    {
        /** @var list<string> $enabled */
        $enabled = app(Settings::class)->get(SettingKey::CatalogSpecSources);
        $options = [];
        foreach (SpecSourceKind::cases() as $kind) {
            if (! in_array($kind->value, $enabled, true)) {
                continue;
            }
            if ($area !== null && ! $kind->allowedFor($area)) {
                continue;
            }
            $options[$kind->value] = $kind->label();
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function extractAreaAttributes(?Area $area, array $raw): array
    {
        if ($area === Area::Care) {
            $result = [];
            foreach (['parameter', 'direction', 'dose_amount', 'unit', 'dose_per_liters', 'package_amount', 'water_type', 'interval_days'] as $key) {
                if (array_key_exists($key, $raw) && $raw[$key] !== null && $raw[$key] !== '') {
                    $result[$key] = $raw[$key];
                }
            }
            if (is_array($raw['contraindications'] ?? null) && $raw['contraindications'] !== []) {
                $result['contraindications'] = array_values($raw['contraindications']);
            }
            if (is_array($raw['packages'] ?? null) && $raw['packages'] !== []) {
                $result['packages'] = array_values($raw['packages']);
            }

            return $result;
        }

        if ($area === Area::Fauna) {
            $result = [];
            foreach (['litraz_min', 'wielkosc_cm', 'grupa_min', 'dieta'] as $key) {
                if (isset($raw[$key]) && $raw[$key] !== '') {
                    $result[$key] = $raw[$key];
                }
            }
            foreach (array_keys(RecordSpecValidator::FAUNA_PARAMETERS) as $param) {
                $pair = $raw[$param] ?? null;
                if (! is_array($pair)) {
                    continue;
                }
                $min = $pair['min'] ?? null;
                $max = $pair['max'] ?? null;
                $minBlank = $min === null || (is_string($min) && trim($min) === '');
                $maxBlank = $max === null || (is_string($max) && trim($max) === '');
                if ($minBlank && $maxBlank) {
                    continue;
                }
                $result[$param] = ['min' => $min, 'max' => $max];
            }

            return $result;
        }

        if ($area === Area::Equipment) {
            $result = [];
            foreach (['power_w', 'flow_l_h', 'water_type'] as $key) {
                if (array_key_exists($key, $raw) && $raw[$key] !== null && $raw[$key] !== '') {
                    $result[$key] = $raw[$key];
                }
            }

            return $result;
        }

        return [];
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
