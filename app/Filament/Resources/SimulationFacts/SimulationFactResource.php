<?php

namespace App\Filament\Resources\SimulationFacts;

use App\Domain\KnowledgeBase\Actions\ReviewSimulationFact;
use App\Domain\KnowledgeBase\Actions\SaveSimulationFact;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\SimulationFact;
use App\Domain\KnowledgeBase\Models\SimulationFeature;
use App\Filament\Resources\SimulationFacts\Pages\ManageSimulationFacts;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class SimulationFactResource extends Resource
{
    protected static ?string $model = SimulationFact::class;

    protected static ?string $slug = 'fakty-symulacji';

    protected static ?string $modelLabel = 'fakt symulacji';

    protected static ?string $pluralModelLabel = 'Fakty symulacji';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    private const PERIODS = ['today' => 'Dziś', 'threeMonths' => 'Za 3 miesiące', 'year' => 'Za rok'];

    public static function getPages(): array
    {
        return ['index' => ManageSimulationFacts::route('/')];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Hidden::make('revision'),
            Select::make('batch_id')->label('Partia')->required()->searchable()->live()
                ->options(fn (): array => Batch::query()->whereIn('state', [Batch::ACTIVE, Batch::SUPERSEDED])
                    ->orderByDesc('id')->get()->mapWithKeys(fn (Batch $batch) => [
                        $batch->id => 'Partia '.$batch->id.' · '.$batch->activated_at?->format('Y-m-d'),
                    ])->all())
                ->default(fn (): ?int => Batch::query()->active()->first()?->id)
                ->afterStateUpdated(fn (Set $set) => $set('entry_id', null)),
            Select::make('feature')->label('Cecha')->required()->live()
                ->afterStateUpdated(fn (Set $set) => $set('entry_id', null))
                ->options(collect(SimulationFeature::cases())->mapWithKeys(fn (SimulationFeature $feature) => [$feature->value => $feature->label()])->all()),
            Select::make('entry_id')->label('Rekord katalogu')->searchable()
                ->visible(fn (Get $get): bool => self::feature($get)?->allows(null) === false)
                ->required()
                ->getSearchResultsUsing(fn (Get $get, string $search): array => self::searchEntries($get, $search))
                ->getOptionLabelUsing(fn ($value): ?string => self::entryLabel(Entry::query()->with('record')->find((int) $value))),
            Select::make('period')->label('Udokumentowany punkt czasowy')->required()->options(self::PERIODS),
            TextInput::make('stage')->label('Wartość opisowa lub etap')->maxLength(160)->required()
                ->visible(fn (Get $get): bool => self::feature($get)?->unit() === null),
            TextInput::make('min')->label('Wartość lub dolna granica')->numeric()->step('any')->required()
                ->suffix(fn (Get $get): ?string => self::feature($get)?->unit())
                ->visible(fn (Get $get): bool => self::feature($get)?->unit() !== null),
            TextInput::make('max')->label('Górna granica przedziału')->numeric()->step('any')
                ->suffix(fn (Get $get): ?string => self::feature($get)?->unit())
                ->visible(fn (Get $get): bool => self::feature($get)?->unit() !== null),
            Textarea::make('conditions')->label('Warunki zastosowania (JSON)')->required()->default('{}')->maxLength(4000)
                ->helperText('Użyj nazw pól małymi literami. Dla pH wpisz ph, dla temperatury w °C wpisz temp_c. Przedziały zawierają min i max. Dla dojrzewania podaj kryteria aktualnych pomiarów ammonia_mg_l i nitrite_mg_l. Pusty obiekt {} oznacza brak dodatkowych warunków.')
                ->columnSpanFull(),
            Textarea::make('initial')->label('Wymagany stan początkowy (JSON)')->required()->default('{}')->maxLength(4000)
                ->helperText('Dojrzewanie i wzrost wymagają stadium (stage). Wzrost wymaga też wysokości początkowej od miejsca osadzenia (size_cm). Liczebność wymaga liczby początkowej (count). Pusty obiekt {} oznacza brak dodatkowych wymagań.')
                ->columnSpanFull(),
            Textarea::make('labels')->label('Polskie etykiety dodatkowych pól (JSON)')->default('{}')->maxLength(4000)
                ->helperText('Dla własnych kluczy warunków lub stanu początkowego podaj ich polskie nazwy, np. {"filter_type": "Rodzaj filtra"}.')
                ->columnSpanFull(),
            TextInput::make('source_ref')->label('Źródło i miejsce w źródle')->required()->maxLength(500)->columnSpanFull(),
            Textarea::make('evidence_quote')->label('Cytat potwierdzający fakt')->required()->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('entry.record'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('batch_id')->label('Partia')->sortable(),
                TextColumn::make('entry.record.legacy_id')->label('Podmiot')->placeholder('Zbiornik')->searchable(),
                TextColumn::make('feature')->label('Cecha')->formatStateUsing(fn (SimulationFeature $state): string => $state->label()),
                TextColumn::make('period')->label('Okres')->formatStateUsing(fn (string $state): string => self::PERIODS[$state]),
                TextColumn::make('status')->label('Stan')->badge()->formatStateUsing(fn (RecordSpecStatus $state): string => match ($state) {
                    RecordSpecStatus::Draft => 'Szkic',
                    RecordSpecStatus::Verified => 'Zatwierdzony',
                    RecordSpecStatus::Disabled => 'Wycofany',
                }),
                TextColumn::make('verified_at')->label('Data akceptacji')->dateTime(),
            ])
            ->headerActions([
                CreateAction::make()->label('Dodaj fakt')
                    ->using(fn (array $data): SimulationFact => app(SaveSimulationFact::class)->handle(self::actor(), $data)),
            ])
            ->recordActions([
                EditAction::make()->label('Edytuj')
                    ->modalDescription('Zmiana zatwierdzonego faktu cofa jego akceptację.')
                    ->modalSubmitActionLabel('Zapisz szkic')
                    ->mutateRecordDataUsing(function (array $data, SimulationFact $record): array {
                        $details = $record->details;
                        $value = $details['value'];

                        return [
                            ...$data,
                            'feature' => $record->feature->value,
                            'stage' => is_string($value) ? $value : null,
                            'min' => is_array($value) ? $value['min'] : null,
                            'max' => is_array($value) ? $value['max'] : null,
                            'conditions' => self::formatConstraints($record, 'conditions'),
                            'initial' => self::formatConstraints($record, 'initial'),
                            'labels' => self::formatConstraints($record, 'labels'),
                        ];
                    })
                    ->using(fn (array $data, SimulationFact $record): SimulationFact => app(SaveSimulationFact::class)->handle(self::actor(), $data, $record)),
                self::reviewAction(true),
                self::reviewAction(false),
            ]);
    }

    private static function reviewAction(bool $approve): Action
    {
        $ability = $approve ? 'verify' : 'withdraw';

        return Action::make($ability)
            ->label($approve ? 'Zatwierdź' : 'Wycofaj akceptację')
            ->color($approve ? 'success' : 'danger')
            ->authorize($ability)
            ->visible(fn (SimulationFact $record): bool => ($record->status === RecordSpecStatus::Verified) !== $approve)
            ->requiresConfirmation()
            ->modalDescription($approve
                ? 'Zatwierdź jako specjalista po sprawdzeniu źródła, cytatu, warunków i stanu początkowego.'
                : 'Fakt przestanie być dostępny w aktualnej wersji pakietu.')
            ->schema([
                Hidden::make('revision')->required(),
                TextEntry::make('source_ref')->label('Źródło'),
                TextEntry::make('evidence_quote')->label('Cytat'),
                TextEntry::make('value')->label('Wartość')->state(function (SimulationFact $record): string {
                    $value = $record->details['value'];

                    return is_array($value) ? $value['min'].'-'.$value['max'].' '.$record->feature->unit() : $value;
                }),
                TextEntry::make('conditions')->label('Warunki')->state(fn (SimulationFact $record): string => self::formatConstraints($record, 'conditions')),
                TextEntry::make('initial')->label('Stan początkowy')->state(fn (SimulationFact $record): string => self::formatConstraints($record, 'initial')),
                TextEntry::make('labels')->label('Polskie etykiety')->state(fn (SimulationFact $record): string => self::formatConstraints($record, 'labels')),
            ])
            ->fillForm(fn (SimulationFact $record): array => ['revision' => $record->revision])
            ->action(function (array $data, SimulationFact $record) use ($approve): void {
                app(ReviewSimulationFact::class)->handle(self::actor(), $record, $approve, $data['revision']);
            });
    }

    /** @param 'initial'|'conditions'|'labels' $key */
    private static function formatConstraints(SimulationFact $record, string $key): string
    {
        return json_encode((object) ($record->details[$key] ?? []), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function actor(): User
    {
        $actor = Filament::auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private static function feature(Get $get): ?SimulationFeature
    {
        return SimulationFeature::tryFrom((string) $get('feature'));
    }

    /** @return array<int, string|null> */
    private static function searchEntries(Get $get, string $search): array
    {
        abort_unless(Gate::forUser(self::actor())->allows('viewAny', SimulationFact::class), 403);

        $feature = self::feature($get);
        $areas = array_filter(Area::cases(), fn (Area $area) => $feature?->allows($area) === true);

        return Entry::query()->inBatch((int) $get('batch_id'))->with('record')
            ->whereHas('record', fn ($query) => $query->whereIn('area', $areas))
            ->where(function ($query) use ($search): void {
                $query->whereHas('record', fn ($query) => $query->whereLike('legacy_id', $search.'%'))
                    ->orWhereLike('name_pl', '%'.$search.'%')
                    ->orWhereLike('name_latin', '%'.$search.'%');
            })
            ->orderBy('position')->limit(30)->get()
            ->mapWithKeys(fn (Entry $entry) => [$entry->id => self::entryLabel($entry)])->all();
    }

    private static function entryLabel(?Entry $entry): ?string
    {
        return $entry === null ? null : $entry->record->legacy_id.' · '.$entry->label();
    }
}
